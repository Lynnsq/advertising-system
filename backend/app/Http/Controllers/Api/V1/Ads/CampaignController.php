<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Ads;

use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\AdPlatform\MultiplierCalculator;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Ads\AdEntityMutationService;
use App\Domain\Ads\AdMetricsAggregator;
use App\Domain\Ads\AdRequestContext;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Ads\BulkAdMutationService;
use App\Domain\Ads\CampaignCloneService;
use App\Domain\Approval\ApprovalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\Ads\Concerns\HandlesAdControllerHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ads\BatchAdMutationRequest;
use App\Http\Requests\Ads\CloneCampaignRequest;
use App\Http\Requests\Ads\InlineAdEntityRequest;
use App\Http\Requests\Ads\PreviewMultipliersRequest;
use App\Http\Requests\Ads\StoreCampaignRequest;
use App\Http\Requests\Ads\UpdateCampaignMultipliersRequest;
use App\Http\Requests\Ads\UpdateCampaignRequest;
use App\Http\Resources\Ads\AdCampaignResource;
use App\Http\Resources\Approvals\ApprovalRequestResource;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class CampaignController extends Controller
{
    use HandlesAdControllerHelpers;

    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'name',
        'campaign_type',
        'targeting_type',
        'status',
        'daily_budget',
        'total_budget',
        'start_date',
        'end_date',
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
        private readonly CampaignCloneService $cloneService,
        private readonly BulkAdMutationService $bulkMutationService,
        private readonly WalmartRuleValidator $ruleValidator,
        private readonly MultiplierCalculator $multiplierCalculator,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
        private readonly ApprovalService $approvalService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AdCampaign::query()
            ->with(['platform', 'adAccount.store', 'adAccount.owner'])
            ->withCount(['adGroups', 'dssLineItems']);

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

        $campaignType = $request->query('campaign_type');
        if (is_string($campaignType) && trim($campaignType) !== '') {
            $query->where('campaign_type', trim($campaignType));
        }

        $targetingType = $request->query('targeting_type');
        if (is_string($targetingType) && trim($targetingType) !== '') {
            $query->where('targeting_type', trim($targetingType));
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $syncState = $request->query('sync_state');
        if (is_string($syncState) && trim($syncState) !== '') {
            $query->where('sync_state', trim($syncState));
        }

        $this->applyAccountRelationFilters($query, $request);

        return $this->paginateWithMetrics(
            query: $query,
            request: $request,
            metricEntityType: 'campaign',
            tableName: 'ad_campaigns',
            sortableModelColumns: self::SORTABLE_COLUMNS,
            resourceClass: AdCampaignResource::class,
            metricsAggregator: $this->metricsAggregator,
            requestContext: $this->requestContext,
        );
    }

    public function store(StoreCampaignRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $adAccountId = (int) $validated['ad_account_id'];
        $adAccount = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::query()->find($adAccountId),
        );

        if (! $adAccount instanceof AdAccount) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad account does not belong to current tenant', 422);
        }

        if (! $this->scopeGuard->allowsAdAccount($user, $adAccount)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        $campaignType = (string) $validated['campaign_type'];
        $totalBudgetRaw = $validated['total_budget'] ?? null;

        $budgetErrors = $this->ruleValidator->validateCampaignBudgets(
            campaignType: $campaignType,
            dailyBudget: $validated['daily_budget'],
            totalBudget: $totalBudgetRaw,
            tenantId: $tenantId,
        );

        if ($budgetErrors !== []) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $budgetErrors[0], 422, ['errors' => ['daily_budget' => $budgetErrors]]);
        }

        $extra = is_array($validated['extra_attributes'] ?? null) ? $validated['extra_attributes'] : [];
        $placements = is_array($validated['placement_multipliers'] ?? null)
            ? $validated['placement_multipliers']
            : (is_array($extra['placement_multipliers'] ?? null) ? $extra['placement_multipliers'] : []);
        $platforms = is_array($validated['platform_multipliers'] ?? null)
            ? $validated['platform_multipliers']
            : (is_array($extra['platform_multipliers'] ?? null) ? $extra['platform_multipliers'] : []);

        if ($placements !== [] || $platforms !== []) {
            $multiplierErrors = $this->ruleValidator->validateMultipliers($placements, $platforms, $tenantId);
            if ($multiplierErrors !== []) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $multiplierErrors[0], 422, ['errors' => ['multipliers' => $multiplierErrors]]);
            }
        }

        if ($placements !== []) {
            $extra['placement_multipliers'] = $placements;
        }
        if ($platforms !== []) {
            $extra['platform_multipliers'] = $platforms;
        }
        if (array_key_exists('bidding_strategy', $validated) && $validated['bidding_strategy'] !== null) {
            $extra['bidding_strategy'] = $validated['bidding_strategy'];
        }

        $campaign = AdCampaign::query()->create([
            'tenant_id' => $tenantId,
            'platform_id' => (int) $adAccount->platform_id,
            'ad_account_id' => $adAccountId,
            'external_id' => 'WM-CMP-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12)),
            'name' => $validated['name'],
            'campaign_type' => $campaignType,
            'targeting_type' => $validated['targeting_type'],
            'status' => $validated['status'] ?? 'enabled',
            'daily_budget' => $this->metricsCalculator->normalizeDecimal($validated['daily_budget'], 2),
            'total_budget' => $totalBudgetRaw !== null && $totalBudgetRaw !== ''
                ? $this->metricsCalculator->normalizeDecimal($totalBudgetRaw, 2)
                : null,
            'budget_rollover' => (bool) ($validated['budget_rollover'] ?? false),
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'] ?? null,
            'sync_state' => 'pending',
            'sync_error' => null,
            'extra_attributes' => $extra !== [] ? $extra : null,
        ]);

        try {
            $result = $this->mutationService->syncCreated(
                entity: $campaign,
                adAccountId: $adAccountId,
                entityType: 'campaign',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdCampaign $fresh */
        $fresh = $result['entity'];
        $fresh->load(['platform', 'adAccount.store', 'adAccount.owner']);
        $fresh->loadCount(['adGroups', 'dssLineItems']);
        $this->attachMetricsToModel($fresh, 'campaign', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdCampaignResource($fresh))->resolve($request),
            201,
        );
    }

    public function show(Request $request, string $campaign): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCampaign($user, $campaign);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $this->attachMetricsToModel($resolved, 'campaign', $request, $this->metricsAggregator, $this->requestContext);

        return ApiResponse::success((new AdCampaignResource($resolved))->resolve($request));
    }

    public function update(UpdateCampaignRequest $request, string $campaign): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCampaign($user, $campaign);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();

        $effectiveStartDate = isset($validated['start_date'])
            ? (string) $validated['start_date']
            : ($resolved->start_date?->format('Y-m-d') ?? '');
        $effectiveEndDate = array_key_exists('end_date', $validated)
            ? ($validated['end_date'] !== null ? (string) $validated['end_date'] : null)
            : $resolved->end_date?->format('Y-m-d');

        if ($effectiveEndDate !== null && $effectiveStartDate !== '' && $effectiveEndDate < $effectiveStartDate) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        $attributes = [];
        foreach (['name', 'status', 'daily_budget', 'total_budget', 'budget_rollover', 'start_date', 'end_date'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }

        $hasExtraUpdate = array_key_exists('extra_attributes', $validated)
            || array_key_exists('placement_multipliers', $validated)
            || array_key_exists('platform_multipliers', $validated)
            || array_key_exists('bidding_strategy', $validated);

        if ($hasExtraUpdate) {
            $extra = is_array($resolved->extra_attributes) ? $resolved->extra_attributes : [];
            if (is_array($validated['extra_attributes'] ?? null)) {
                $extra = [...$extra, ...$validated['extra_attributes']];
            }
            if (array_key_exists('placement_multipliers', $validated)) {
                $extra['placement_multipliers'] = $validated['placement_multipliers'] ?? [];
            }
            if (array_key_exists('platform_multipliers', $validated)) {
                $extra['platform_multipliers'] = $validated['platform_multipliers'] ?? [];
            }
            if (array_key_exists('bidding_strategy', $validated)) {
                $extra['bidding_strategy'] = $validated['bidding_strategy'];
            }
            $attributes['extra_attributes'] = $extra;
        }

        $tenantId = (int) $resolved->tenant_id;
        $this->validateCampaignUpdateAttributes($resolved, $attributes, $tenantId);

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey($request);
        $syncOptions = $this->buildSyncOptions($request, $this->requestContext);

        $approval = $this->approvalService->evaluateCampaignMutation(
            user: $user,
            campaign: $resolved,
            attributes: $attributes,
            actionType: 'campaign_budget_increase',
            idempotencyKey: $idempotencyKey,
            options: $syncOptions,
        );

        if ($approval instanceof ApprovalRequest) {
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
                entityType: 'campaign',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: $syncOptions,
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdCampaign $fresh */
        $fresh = $result['entity'];
        $fresh->load(['platform', 'adAccount.store', 'adAccount.owner']);
        $fresh->loadCount(['adGroups', 'dssLineItems']);
        $this->attachMetricsToModel($fresh, 'campaign', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdCampaignResource($fresh))->resolve($request),
        );
    }

    public function destroy(Request $request, string $campaign): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCampaign($user, $campaign);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'ads',
            action: 'delete_campaign',
            auditableType: AdCampaign::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function inline(InlineAdEntityRequest $request, string $campaign): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCampaign($user, $campaign);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $field = (string) $validated['field'];
        $value = $validated['value'];

        $attributes = match ($field) {
            'name' => $this->validateInlineName($value),
            'status' => $this->validateInlineStatus($value),
            'daily_budget' => $this->validateInlineNumeric($field, $value, false),
            'total_budget' => $this->validateInlineNumeric($field, $value, true),
            'budget_rollover' => ['budget_rollover' => filter_var($value, FILTER_VALIDATE_BOOLEAN)],
            'end_date' => $this->validateInlineEndDate($resolved, $value),
            'bidding_strategy' => [
                'extra_attributes' => [
                    ...(is_array($resolved->extra_attributes) ? $resolved->extra_attributes : []),
                    'bidding_strategy' => is_string($value) ? trim($value) : null,
                ],
            ],
            default => throw ValidationException::withMessages(['field' => ["Inline edit field '{$field}' is not supported for campaigns."]]),
        };

        $this->validateCampaignUpdateAttributes($resolved, $attributes, (int) $resolved->tenant_id);

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );
        $options = [
            ...$this->buildSyncOptions($request, $this->requestContext),
            'audit_action' => "inline_update_campaign_{$field}",
        ];

        $approval = $this->approvalService->evaluateCampaignMutation(
            user: $user,
            campaign: $resolved,
            attributes: $attributes,
            actionType: 'campaign_budget_increase',
            idempotencyKey: $idempotencyKey,
            options: $options,
        );

        if ($approval instanceof ApprovalRequest) {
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
                entityType: 'campaign',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: $options,
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdCampaign $fresh */
        $fresh = $result['entity'];
        $fresh->load(['platform', 'adAccount.store', 'adAccount.owner']);
        $fresh->loadCount(['adGroups', 'dssLineItems']);
        $this->attachMetricsToModel($fresh, 'campaign', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdCampaignResource($fresh))->resolve($request),
        );
    }

    public function retrySync(Request $request, string $campaign): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCampaign($user, $campaign);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->retrySync(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'campaign',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdCampaign $fresh */
        $fresh = $result['entity'];
        $fresh->load(['platform', 'adAccount.store', 'adAccount.owner']);
        $fresh->loadCount(['adGroups', 'dssLineItems']);
        $this->attachMetricsToModel($fresh, 'campaign', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdCampaignResource($fresh))->resolve($request),
        );
    }

    public function updateMultipliers(UpdateCampaignMultipliersRequest $request, string $campaign): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCampaign($user, $campaign);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $placements = (array) ($validated['placement_multipliers'] ?? []);
        $platforms = (array) ($validated['platform_multipliers'] ?? []);

        $errors = $this->ruleValidator->validateMultipliers(
            $placements,
            $platforms,
            (int) $resolved->tenant_id,
        );

        if ($errors !== []) {
            throw ValidationException::withMessages(['multipliers' => $errors]);
        }

        $extra = is_array($resolved->extra_attributes) ? $resolved->extra_attributes : [];
        $extra['placement_multipliers'] = $placements;
        $extra['platform_multipliers'] = $platforms;

        if (array_key_exists('bidding_strategy', $validated)) {
            $extra['bidding_strategy'] = $validated['bidding_strategy'];
        }
        if (array_key_exists('base_bid', $validated) && $validated['base_bid'] !== null && $validated['base_bid'] !== '') {
            $extra['base_bid'] = $this->metricsCalculator->normalizeDecimal($validated['base_bid'], 4);
        }

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'campaign',
                attributesToSave: ['extra_attributes' => $extra],
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: [
                    ...$this->buildSyncOptions($request, $this->requestContext),
                    'audit_action' => 'update_campaign_multipliers',
                ],
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdCampaign $fresh */
        $fresh = $result['entity'];
        $fresh->load(['platform', 'adAccount.store', 'adAccount.owner']);
        $fresh->loadCount(['adGroups', 'dssLineItems']);
        $this->attachMetricsToModel($fresh, 'campaign', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdCampaignResource($fresh))->resolve($request),
        );
    }

    public function previewMultipliers(PreviewMultipliersRequest $request, ?string $campaign = null): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $campaignModel = null;
        if ($campaign !== null) {
            $resolved = $this->findScopedCampaign($user, $campaign);
            if ($resolved instanceof JsonResponse) {
                return $resolved;
            }
            $campaignModel = $resolved;
        }

        $campaignExtra = $campaignModel instanceof AdCampaign && is_array($campaignModel->extra_attributes)
            ? $campaignModel->extra_attributes
            : [];

        $baseBid = $validated['base_bid'] ?? null;
        if ($baseBid === null || $baseBid === '') {
            if (isset($campaignExtra['base_bid']) && is_numeric($campaignExtra['base_bid'])) {
                $baseBid = $campaignExtra['base_bid'];
            } elseif ($campaignModel instanceof AdCampaign) {
                $firstGroupBid = $this->dataScopeResolver->withoutAdDataScope(
                    static fn () => AdGroup::query()
                        ->where('campaign_id', $campaignModel->id)
                        ->orderBy('id')
                        ->value('default_bid'),
                );
                $baseBid = is_numeric($firstGroupBid) && (float) $firstGroupBid > 0 ? $firstGroupBid : '1.0000';
            } else {
                $baseBid = '1.0000';
            }
        }

        $placements = array_key_exists('placement_multipliers', $validated)
            ? (array) $validated['placement_multipliers']
            : (is_array($campaignExtra['placement_multipliers'] ?? null) ? $campaignExtra['placement_multipliers'] : []);

        $platforms = array_key_exists('platform_multipliers', $validated)
            ? (array) $validated['platform_multipliers']
            : (is_array($campaignExtra['platform_multipliers'] ?? null) ? $campaignExtra['platform_multipliers'] : []);

        $tenantWarn = $this->tenantContext->tenant()?->settings['max_effective_cpc_multiplier_warn'] ?? null;
        $warnThreshold = $validated['warn_threshold'] ?? (is_numeric($tenantWarn) ? $tenantWarn : null);

        try {
            $matrix = $this->multiplierCalculator->calculate(
                baseBid: is_numeric($baseBid) ? $baseBid : (string) $baseBid,
                placementMultipliers: $placements,
                platformMultipliers: $platforms,
                warnThreshold: is_numeric($warnThreshold) ? $warnThreshold : null,
            );
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($matrix);
    }

    public function clone(CloneCampaignRequest $request, string $campaign): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCampaign($user, $campaign);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->cloneService->clone(
                user: $user,
                sourceCampaign: $resolved,
                payload: $request->validated(),
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        $clonedCampaign = $result['campaign'];
        $clonedCampaign->loadCount(['adGroups', 'dssLineItems']);
        $this->attachMetricsToModel($clonedCampaign, 'campaign', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdCampaignResource($clonedCampaign))->resolve($request),
            201,
        );
    }

    public function batch(BatchAdMutationRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $action = strtolower(trim((string) ($validated['action'] ?? '')));
        $allowedActions = ['enable', 'pause', 'delete', 'set_daily_budget', 'adjust_daily_budget_pct', 'adjust_daily_budget_fixed'];
        if (! in_array($action, $allowedActions, true)) {
            throw ValidationException::withMessages([
                'action' => ["Action '{$action}' is not supported for campaigns."],
            ]);
        }

        $valueType = isset($validated['value_type']) && is_string($validated['value_type'])
            ? strtolower(trim($validated['value_type']))
            : null;
        $value = $validated['value'] ?? null;

        if (! in_array($action, ['enable', 'pause', 'delete'], true)) {
            if ($value === null || $value === '') {
                throw ValidationException::withMessages([
                    'value' => ['Value is required for this batch action.'],
                ]);
            }

            try {
                $this->metricsCalculator->normalizeDecimal(is_numeric($value) ? $value : (string) $value, 4);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'value' => ['Value must be a valid decimal number.'],
                ]);
            }
        }

        $uniqueIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, (array) ($validated['ids'] ?? [])),
            static fn (int $id): bool => $id > 0,
        )));

        if ($uniqueIds === []) {
            throw ValidationException::withMessages(['ids' => ['At least one valid target ID is required.']]);
        }

        $campaignsById = $this->dataScopeResolver->withoutAdDataScope(
            static fn () => AdCampaign::query()
                ->whereIn('id', $uniqueIds)
                ->get()
                ->keyBy('id'),
        );

        /** @var list<AdCampaign> $orderedCampaigns */
        $orderedCampaigns = [];
        foreach ($uniqueIds as $id) {
            $campaign = $campaignsById->get($id);
            if (! $campaign instanceof AdCampaign) {
                throw (new ModelNotFoundException)->setModel(AdCampaign::class, [$id]);
            }

            if (! $this->scopeGuard->allowsCampaign($user, $campaign)) {
                throw new AccessDeniedHttpException('Insufficient data scope for one or more selected entities.');
            }

            $orderedCampaigns[] = $campaign;
        }

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );
        $syncOptions = $this->buildSyncOptions($request, $this->requestContext);

        $approval = $this->approvalService->evaluateCampaignBatchMutation(
            user: $user,
            campaigns: $orderedCampaigns,
            action: $action,
            valueType: $valueType,
            value: $value,
            idempotencyKey: $idempotencyKey,
            options: $syncOptions,
        );

        if ($approval instanceof ApprovalRequest) {
            return ApiResponse::success([
                'approval_required' => true,
                'execution_status' => 'pending_approval',
                'approval_request' => (new ApprovalRequestResource($approval))->resolve($request),
            ], 'pending_approval', 202);
        }

        try {
            $response = $this->bulkMutationService->handle(
                user: $user,
                entityType: 'campaigns',
                payload: $validated,
                idempotencyKey: $idempotencyKey,
                options: $syncOptions,
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        return ApiResponse::success($response['data'], 'ok', $response['http_status']);
    }

    private function findScopedCampaign(User $user, string $rawCampaignId): AdCampaign|JsonResponse
    {
        return $this->findScopedModel(
            user: $user,
            rawId: $rawCampaignId,
            modelClass: AdCampaign::class,
            relations: ['platform', 'adAccount.store', 'adAccount.owner'],
            scopeCheck: fn (User $u, AdCampaign $c): bool => $this->scopeGuard->allowsCampaign($u, $c),
            dataScopeResolver: $this->dataScopeResolver,
            notFoundMessage: 'Campaign not found',
            withCount: ['adGroups', 'dssLineItems'],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function validateCampaignUpdateAttributes(AdCampaign $campaign, array $attributes, int $tenantId): void
    {
        if (array_key_exists('daily_budget', $attributes) || array_key_exists('total_budget', $attributes)) {
            $dailyRaw = $attributes['daily_budget'] ?? $campaign->daily_budget;
            $totalRaw = array_key_exists('total_budget', $attributes)
                ? $attributes['total_budget']
                : $campaign->total_budget;

            $budgetErrors = $this->ruleValidator->validateCampaignBudgets(
                campaignType: (string) $campaign->campaign_type,
                dailyBudget: is_numeric($dailyRaw) ? $dailyRaw : (string) $dailyRaw,
                totalBudget: $totalRaw === null || $totalRaw === '' ? null : (is_numeric($totalRaw) ? $totalRaw : (string) $totalRaw),
                tenantId: $tenantId,
            );

            if ($budgetErrors !== []) {
                $errorField = array_key_exists('daily_budget', $attributes) ? 'daily_budget' : 'total_budget';
                throw ValidationException::withMessages([$errorField => $budgetErrors]);
            }
        }

        if (isset($attributes['extra_attributes']) && is_array($attributes['extra_attributes'])) {
            $placements = is_array($attributes['extra_attributes']['placement_multipliers'] ?? null)
                ? $attributes['extra_attributes']['placement_multipliers']
                : [];
            $platforms = is_array($attributes['extra_attributes']['platform_multipliers'] ?? null)
                ? $attributes['extra_attributes']['platform_multipliers']
                : [];

            if ($placements !== [] || $platforms !== []) {
                $multiplierErrors = $this->ruleValidator->validateMultipliers($placements, $platforms, $tenantId);
                if ($multiplierErrors !== []) {
                    throw ValidationException::withMessages(['multipliers' => $multiplierErrors]);
                }
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function validateInlineName(mixed $value): array
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 255) {
            throw ValidationException::withMessages(['value' => ['Campaign name must be a non-empty string up to 255 characters.']]);
        }

        return ['name' => trim($value)];
    }

    /**
     * @return array<string, string>
     */
    private function validateInlineStatus(mixed $value): array
    {
        if (! is_string($value) || ! in_array($value, ['enabled', 'paused', 'scheduled', 'ended', 'proposal'], true)) {
            throw ValidationException::withMessages(['value' => ['Invalid campaign status.']]);
        }

        return ['status' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateInlineNumeric(string $field, mixed $value, bool $nullable): array
    {
        if ($nullable && ($value === null || $value === '')) {
            return [$field => null];
        }

        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['value' => ["{$field} must be numeric."]]);
        }

        return [$field => $value];
    }

    /**
     * @return array<string, ?string>
     */
    private function validateInlineEndDate(AdCampaign $campaign, mixed $value): array
    {
        if ($value === null || $value === '') {
            return ['end_date' => null];
        }

        if (! is_string($value) || strtotime($value) === false) {
            throw ValidationException::withMessages(['value' => ['end_date must be a valid date.']]);
        }

        $normalized = date('Y-m-d', strtotime($value));
        $start = $campaign->start_date?->format('Y-m-d') ?? '';
        if ($start !== '' && $normalized < $start) {
            throw ValidationException::withMessages(['value' => ['End date must be on or after start date.']]);
        }

        return ['end_date' => $normalized];
    }
}
