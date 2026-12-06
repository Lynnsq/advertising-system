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
use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\Ads\Concerns\HandlesAdControllerHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ads\BatchAdMutationRequest;
use App\Http\Requests\Ads\InlineAdEntityRequest;
use App\Http\Requests\Ads\StoreAdGroupRequest;
use App\Http\Requests\Ads\UpdateAdGroupRequest;
use App\Http\Resources\Ads\AdGroupResource;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdGroupController extends Controller
{
    use HandlesAdControllerHelpers;

    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'name',
        'status',
        'default_bid',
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
        $query = AdGroup::query()
            ->with(['adAccount', 'campaign'])
            ->withCount(['adItems', 'adKeywords']);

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

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $syncState = $request->query('sync_state');
        if (is_string($syncState) && trim($syncState) !== '') {
            $query->where('sync_state', trim($syncState));
        }

        $campaignType = $request->query('campaign_type');
        $targetingType = $request->query('targeting_type');
        if ((is_string($campaignType) && trim($campaignType) !== '') || (is_string($targetingType) && trim($targetingType) !== '')) {
            $query->whereHas('campaign', static function ($sub) use ($campaignType, $targetingType): void {
                if (is_string($campaignType) && trim($campaignType) !== '') {
                    $sub->where('campaign_type', trim($campaignType));
                }
                if (is_string($targetingType) && trim($targetingType) !== '') {
                    $sub->where('targeting_type', trim($targetingType));
                }
            });
        }

        $this->applyAccountRelationFilters($query, $request);

        return $this->paginateWithMetrics(
            query: $query,
            request: $request,
            metricEntityType: 'ad_group',
            tableName: 'ad_groups',
            sortableModelColumns: self::SORTABLE_COLUMNS,
            resourceClass: AdGroupResource::class,
            metricsAggregator: $this->metricsAggregator,
            requestContext: $this->requestContext,
        );
    }

    public function store(StoreAdGroupRequest $request): JsonResponse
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

        if (isset($validated['ad_account_id']) && (int) $validated['ad_account_id'] !== (int) $campaign->ad_account_id) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Ad account does not match selected campaign', 422);
        }

        $bidErrors = $this->ruleValidator->validateBid(
            campaignType: $campaign->campaign_type,
            targetingType: $campaign->targeting_type,
            bid: $validated['default_bid'],
            tenantId: $tenantId,
        );

        if ($bidErrors !== []) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $bidErrors[0], 422, ['errors' => ['default_bid' => $bidErrors]]);
        }

        $adGroup = AdGroup::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => (int) $campaign->ad_account_id,
            'campaign_id' => (int) $campaign->id,
            'external_id' => 'WM-ADG-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12)),
            'name' => $validated['name'],
            'status' => $validated['status'] ?? 'enabled',
            'default_bid' => $this->metricsCalculator->normalizeDecimal($validated['default_bid'], 4),
            'sync_state' => 'pending',
            'sync_error' => null,
            'extra_attributes' => $validated['extra_attributes'] ?? null,
        ]);

        try {
            $result = $this->mutationService->syncCreated(
                entity: $adGroup,
                adAccountId: (int) $campaign->ad_account_id,
                entityType: 'ad_group',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdGroup $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign']);
        $fresh->loadCount(['adItems', 'adKeywords']);
        $this->attachMetricsToModel($fresh, 'ad_group', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdGroupResource($fresh))->resolve($request),
            201,
        );
    }

    public function show(Request $request, string $adGroup): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdGroup($user, $adGroup);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $this->attachMetricsToModel($resolved, 'ad_group', $request, $this->metricsAggregator, $this->requestContext);

        return ApiResponse::success((new AdGroupResource($resolved))->resolve($request));
    }

    public function update(UpdateAdGroupRequest $request, string $adGroup): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdGroup($user, $adGroup);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'ad_group',
                attributesToSave: $request->validated(),
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdGroup $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign']);
        $fresh->loadCount(['adItems', 'adKeywords']);
        $this->attachMetricsToModel($fresh, 'ad_group', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdGroupResource($fresh))->resolve($request),
        );
    }

    public function destroy(Request $request, string $adGroup): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdGroup($user, $adGroup);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'ads',
            action: 'delete_ad_group',
            auditableType: AdGroup::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function inline(InlineAdEntityRequest $request, string $adGroup): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdGroup($user, $adGroup);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $field = (string) $validated['field'];
        $value = $validated['value'];

        $attributes = match ($field) {
            'name' => is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= 255
                ? ['name' => trim($value)]
                : throw ValidationException::withMessages(['value' => ['Ad group name must be a non-empty string up to 255 characters.']]),
            'status' => is_string($value) && in_array($value, ['enabled', 'paused'], true)
                ? ['status' => $value]
                : throw ValidationException::withMessages(['value' => ['Invalid ad group status.']]),
            'default_bid' => is_numeric($value)
                ? ['default_bid' => $value]
                : throw ValidationException::withMessages(['value' => ['default_bid must be numeric.']]),
            default => throw ValidationException::withMessages(['field' => ["Inline edit field '{$field}' is not supported for ad groups."]]),
        };

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'ad_group',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: [
                    ...$this->buildSyncOptions($request, $this->requestContext),
                    'audit_action' => "inline_update_ad_group_{$field}",
                ],
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdGroup $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign']);
        $fresh->loadCount(['adItems', 'adKeywords']);
        $this->attachMetricsToModel($fresh, 'ad_group', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdGroupResource($fresh))->resolve($request),
        );
    }

    public function retrySync(Request $request, string $adGroup): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdGroup($user, $adGroup);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->retrySync(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'ad_group',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdGroup $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign']);
        $fresh->loadCount(['adItems', 'adKeywords']);
        $this->attachMetricsToModel($fresh, 'ad_group', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdGroupResource($fresh))->resolve($request),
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
                entityType: 'ad_groups',
                payload: $validated,
                idempotencyKey: $idempotencyKey,
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        return ApiResponse::success($response['data'], 'ok', $response['http_status']);
    }

    private function findScopedAdGroup(User $user, string $rawAdGroupId): AdGroup|JsonResponse
    {
        return $this->findScopedModel(
            user: $user,
            rawId: $rawAdGroupId,
            modelClass: AdGroup::class,
            relations: ['adAccount', 'campaign'],
            scopeCheck: fn (User $u, AdGroup $g): bool => $this->scopeGuard->allowsAdGroup($u, $g),
            dataScopeResolver: $this->dataScopeResolver,
            notFoundMessage: 'Ad group not found',
            withCount: ['adItems', 'adKeywords'],
        );
    }
}
