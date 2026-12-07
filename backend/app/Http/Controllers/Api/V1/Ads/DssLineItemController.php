<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Ads;

use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Ads\AdEntityMutationService;
use App\Domain\Ads\AdMetricsAggregator;
use App\Domain\Ads\AdRequestContext;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Ads\BulkAdMutationService;
use App\Domain\Approval\ApprovalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\Ads\Concerns\HandlesAdControllerHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ads\BatchAdMutationRequest;
use App\Http\Requests\Ads\InlineAdEntityRequest;
use App\Http\Requests\Ads\StoreDssLineItemRequest;
use App\Http\Requests\Ads\UpdateDssLineItemRequest;
use App\Http\Resources\Ads\DssLineItemResource;
use App\Http\Resources\Approvals\ApprovalRequestResource;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\DssLineItem;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DssLineItemController extends Controller
{
    use HandlesAdControllerHelpers;

    /**
     * @var list<string>
     */
    public const array SUPPORTED_PLACEMENT_SLOTS = [
        'homepage_hero',
        'category_banner',
        'search_top_banner',
        'item_page_display',
        'browse_sidebar',
        'app_interstitial',
    ];

    /**
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = [
        'id',
        'name',
        'billing_model',
        'cpm_bid',
        'budget',
        'status',
        'sync_state',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly AdRequestContext $requestContext,
        private readonly AdMetricsAggregator $metricsAggregator,
        private readonly AdEntityMutationService $mutationService,
        private readonly BulkAdMutationService $bulkMutationService,
        private readonly WalmartRuleValidator $ruleValidator,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = DssLineItem::query()
            ->with(['adAccount.store', 'campaign', 'creative']);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('name', 'like', $term)
                    ->orWhere('external_id', 'like', $term);
            });
        }

        $adAccountId = $request->query('ad_account_id') ?? $request->query('account_id');
        if (is_numeric($adAccountId) && (int) $adAccountId > 0) {
            $query->where('ad_account_id', (int) $adAccountId);
        }

        $campaignId = $request->query('campaign_id');
        if (is_numeric($campaignId) && (int) $campaignId > 0) {
            $query->where('campaign_id', (int) $campaignId);
        }

        $creativeId = $request->query('creative_id');
        if (is_numeric($creativeId) && (int) $creativeId > 0) {
            $query->where('creative_id', (int) $creativeId);
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $syncState = $request->query('sync_state');
        if (is_string($syncState) && trim($syncState) !== '') {
            $query->where('sync_state', trim($syncState));
        }

        $placementSlot = $request->query('placement_slot');
        if (is_string($placementSlot) && trim($placementSlot) !== '') {
            $query->whereJsonContains('placement_slots', strtolower(trim($placementSlot)));
        }

        $externallyModified = $this->parseBoolQuery($request->query('externally_modified'));
        if ($externallyModified === true) {
            $query->where('extra_attributes->externally_modified', true);
        } elseif ($externallyModified === false) {
            $query->where(static function ($sub): void {
                $sub->whereNull('extra_attributes')
                    ->orWhereNull('extra_attributes->externally_modified')
                    ->orWhere('extra_attributes->externally_modified', false);
            });
        }

        $this->applyAccountRelationFilters($query, $request);

        return $this->paginateWithMetrics(
            query: $query,
            request: $request,
            metricEntityType: 'dss_line_item',
            tableName: 'dss_line_items',
            sortableModelColumns: self::SORTABLE_COLUMNS,
            resourceClass: DssLineItemResource::class,
            metricsAggregator: $this->metricsAggregator,
            requestContext: $this->requestContext,
        );
    }

    public function store(StoreDssLineItemRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $campaignId = (int) $validated['campaign_id'];
        $campaign = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdCampaign => AdCampaign::query()->find($campaignId),
        );

        if (! $campaign instanceof AdCampaign) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected campaign does not belong to current tenant', 422);
        }

        if (! $this->scopeGuard->allowsCampaign($user, $campaign)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        if ($campaign->campaign_type !== 'dss') {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'DSS line items can only be created under DSS campaigns', 422);
        }

        if (isset($validated['ad_account_id']) && (int) $validated['ad_account_id'] !== (int) $campaign->ad_account_id) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Ad account does not match selected campaign', 422);
        }

        $creativeId = isset($validated['creative_id']) && $validated['creative_id'] !== null
            ? (int) $validated['creative_id']
            : null;

        if ($creativeId !== null) {
            $creativeError = $this->validateCreativeForAccount($creativeId, (int) $campaign->ad_account_id);
            if ($creativeError instanceof JsonResponse) {
                return $creativeError;
            }
        }

        $dssErrors = $this->ruleValidator->validateDssLineItem(
            cpmBid: $validated['cpm_bid'],
            budget: $validated['budget'],
            tenantId: $tenantId,
        );

        if ($dssErrors !== []) {
            $errorField = str_contains(strtolower($dssErrors[0]), 'budget') && ! str_contains(strtolower($dssErrors[0]), 'cpm')
                ? 'budget'
                : 'cpm_bid';

            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $dssErrors[0], 422, ['errors' => [$errorField => $dssErrors]]);
        }

        $lineItem = DssLineItem::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => (int) $campaign->ad_account_id,
            'campaign_id' => (int) $campaign->id,
            'creative_id' => $creativeId,
            'external_id' => 'WM-DLI-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12)),
            'name' => $validated['name'],
            'billing_model' => 'cpm',
            'cpm_bid' => $this->metricsCalculator->normalizeDecimal($validated['cpm_bid'], 4),
            'budget' => $this->metricsCalculator->normalizeDecimal($validated['budget'], 2),
            'audience_segments' => array_values((array) ($validated['audience_segments'] ?? [])),
            'placement_slots' => array_values((array) ($validated['placement_slots'] ?? [])),
            'status' => $validated['status'] ?? 'enabled',
            'sync_state' => 'pending',
            'sync_error' => null,
            'extra_attributes' => $validated['extra_attributes'] ?? null,
        ]);

        try {
            $result = $this->mutationService->syncCreated(
                entity: $lineItem,
                adAccountId: (int) $campaign->ad_account_id,
                entityType: 'dss_line_item',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var DssLineItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount.store', 'campaign', 'creative']);
        $this->attachMetricsToModel($fresh, 'dss_line_item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new DssLineItemResource($fresh))->resolve($request),
            201,
        );
    }

    public function show(Request $request, string $dssLineItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedDssLineItem($user, $dssLineItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $this->attachMetricsToModel($resolved, 'dss_line_item', $request, $this->metricsAggregator, $this->requestContext);

        return ApiResponse::success((new DssLineItemResource($resolved))->resolve($request));
    }

    public function update(UpdateDssLineItemRequest $request, string $dssLineItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedDssLineItem($user, $dssLineItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();

        if (array_key_exists('creative_id', $validated) && $validated['creative_id'] !== null) {
            $creativeError = $this->validateCreativeForAccount((int) $validated['creative_id'], (int) $resolved->ad_account_id);
            if ($creativeError instanceof JsonResponse) {
                return $creativeError;
            }
        }

        if (array_key_exists('cpm_bid', $validated) || array_key_exists('budget', $validated)) {
            $cpmBidRaw = $validated['cpm_bid'] ?? $resolved->cpm_bid;
            $budgetRaw = $validated['budget'] ?? $resolved->budget;

            $dssErrors = $this->ruleValidator->validateDssLineItem(
                cpmBid: is_numeric($cpmBidRaw) ? $cpmBidRaw : (string) $cpmBidRaw,
                budget: is_numeric($budgetRaw) ? $budgetRaw : (string) $budgetRaw,
                tenantId: (int) $resolved->tenant_id,
            );

            if ($dssErrors !== []) {
                $errorField = match (true) {
                    ! array_key_exists('cpm_bid', $validated) => 'budget',
                    ! array_key_exists('budget', $validated) => 'cpm_bid',
                    str_contains(strtolower($dssErrors[0]), 'budget') && ! str_contains(strtolower($dssErrors[0]), 'cpm') => 'budget',
                    default => 'cpm_bid',
                };

                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $dssErrors[0], 422, ['errors' => [$errorField => $dssErrors]]);
            }
        }

        $attributes = $validated;
        if (array_key_exists('audience_segments', $attributes)) {
            $attributes['audience_segments'] = is_array($attributes['audience_segments'])
                ? array_values($attributes['audience_segments'])
                : [];
        }
        if (array_key_exists('placement_slots', $attributes)) {
            $attributes['placement_slots'] = is_array($attributes['placement_slots'])
                ? array_values($attributes['placement_slots'])
                : [];
        }
        if (array_key_exists('cpm_bid', $attributes)) {
            $attributes['cpm_bid'] = $this->metricsCalculator->normalizeDecimal($attributes['cpm_bid'], 4);
        }
        if (array_key_exists('budget', $attributes)) {
            $attributes['budget'] = $this->metricsCalculator->normalizeDecimal($attributes['budget'], 2);
        }

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey($request);
        $options = $this->buildSyncOptions($request, $this->requestContext);

        $approval = app(ApprovalService::class)->evaluateDssLineItemMutation(
            $user,
            $resolved,
            $attributes,
            'update_dss_line_item',
            $idempotencyKey,
            $options,
        );

        if ($approval !== null) {
            return ApiResponse::success([
                'approval_required' => true,
                'execution_status' => 'pending_approval',
                'approval_request' => (new ApprovalRequestResource($approval))->resolve($request),
            ], 'pending_approval', 202);
        }

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'dss_line_item',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: $options,
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var DssLineItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount.store', 'campaign', 'creative']);
        $this->attachMetricsToModel($fresh, 'dss_line_item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new DssLineItemResource($fresh))->resolve($request),
        );
    }

    public function destroy(Request $request, string $dssLineItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedDssLineItem($user, $dssLineItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'ads',
            action: 'delete_dss_line_item',
            auditableType: DssLineItem::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function inline(InlineAdEntityRequest $request, string $dssLineItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedDssLineItem($user, $dssLineItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $field = (string) $validated['field'];
        $value = $validated['value'];

        $attributes = match ($field) {
            'name' => is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= 255
                ? ['name' => trim($value)]
                : throw ValidationException::withMessages(['value' => ['Line item name must be a non-empty string up to 255 characters.']]),
            'status' => is_string($value) && in_array($value, ['enabled', 'paused'], true)
                ? ['status' => $value]
                : throw ValidationException::withMessages(['value' => ['Invalid DSS line item status.']]),
            'cpm_bid' => $this->validateInlineDssNumeric($resolved, 'cpm_bid', $value),
            'budget' => $this->validateInlineDssNumeric($resolved, 'budget', $value),
            default => throw ValidationException::withMessages(['field' => ["Inline edit field '{$field}' is not supported for DSS line items."]]),
        };

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );
        $actionType = "inline_update_dss_line_item_{$field}";
        $options = [
            ...$this->buildSyncOptions($request, $this->requestContext),
            'audit_action' => $actionType,
        ];

        $approval = app(ApprovalService::class)->evaluateDssLineItemMutation(
            $user,
            $resolved,
            $attributes,
            $actionType,
            $idempotencyKey,
            $options,
        );

        if ($approval !== null) {
            return ApiResponse::success([
                'approval_required' => true,
                'execution_status' => 'pending_approval',
                'approval_request' => (new ApprovalRequestResource($approval))->resolve($request),
            ], 'pending_approval', 202);
        }

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'dss_line_item',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: $options,
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var DssLineItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount.store', 'campaign', 'creative']);
        $this->attachMetricsToModel($fresh, 'dss_line_item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new DssLineItemResource($fresh))->resolve($request),
        );
    }

    public function retrySync(Request $request, string $dssLineItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedDssLineItem($user, $dssLineItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->retrySync(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'dss_line_item',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var DssLineItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount.store', 'campaign', 'creative']);
        $this->attachMetricsToModel($fresh, 'dss_line_item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new DssLineItemResource($fresh))->resolve($request),
        );
    }

    public function batch(BatchAdMutationRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );

        try {
            $response = $this->bulkMutationService->handle(
                user: $user,
                entityType: 'dss_line_items',
                payload: $validated,
                idempotencyKey: $idempotencyKey,
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        return ApiResponse::success($response['data'], 'ok', $response['http_status']);
    }

    private function findScopedDssLineItem(User $user, string $rawLineItemId): DssLineItem|JsonResponse
    {
        return $this->findScopedModel(
            user: $user,
            rawId: $rawLineItemId,
            modelClass: DssLineItem::class,
            relations: ['adAccount.store', 'campaign', 'creative'],
            scopeCheck: fn (User $u, DssLineItem $item): bool => $this->scopeGuard->allowsDssLineItem($u, $item),
            dataScopeResolver: $this->dataScopeResolver,
            notFoundMessage: 'DSS line item not found',
        );
    }

    private function validateCreativeForAccount(int $creativeId, int $adAccountId): ?JsonResponse
    {
        $creative = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdCreative => AdCreative::query()->find($creativeId),
        );

        if (! $creative instanceof AdCreative) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected creative does not belong to current tenant', 422);
        }

        if ((int) $creative->ad_account_id !== $adAccountId) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected creative does not belong to the campaign ad account', 422);
        }

        if ($creative->creative_type !== 'dss_display') {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected creative must be a dss_display creative', 422);
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function validateInlineDssNumeric(DssLineItem $lineItem, string $field, mixed $value): array
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['value' => ["{$field} must be numeric."]]);
        }

        $cpmBid = $field === 'cpm_bid' ? $value : $lineItem->cpm_bid;
        $budget = $field === 'budget' ? $value : $lineItem->budget;

        $errors = $this->ruleValidator->validateDssLineItem(
            cpmBid: is_numeric($cpmBid) ? $cpmBid : (string) $cpmBid,
            budget: is_numeric($budget) ? $budget : (string) $budget,
            tenantId: (int) $lineItem->tenant_id,
        );

        if ($errors !== []) {
            throw ValidationException::withMessages([$field => $errors]);
        }

        $scale = $field === 'cpm_bid' ? 4 : 2;

        return [$field => $this->metricsCalculator->normalizeDecimal($value, $scale)];
    }
}
