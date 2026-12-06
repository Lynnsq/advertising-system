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
use App\Http\Requests\Ads\StoreAdKeywordRequest;
use App\Http\Requests\Ads\UpdateAdKeywordRequest;
use App\Http\Resources\Ads\AdKeywordResource;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class KeywordController extends Controller
{
    use HandlesAdControllerHelpers;

    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'keyword_text',
        'match_type',
        'bid',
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
        $query = AdKeyword::query()->with(['adAccount', 'campaign', 'adGroup']);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('keyword_text', 'like', $term)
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

        $adGroupId = $request->query('ad_group_id');
        if (is_numeric($adGroupId) && (int) $adGroupId > 0) {
            $query->where('ad_group_id', (int) $adGroupId);
        }

        $matchType = $request->query('match_type');
        if (is_string($matchType) && trim($matchType) !== '') {
            $query->where('match_type', strtolower(trim($matchType)));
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
            metricEntityType: 'keyword',
            tableName: 'ad_keywords',
            sortableModelColumns: self::SORTABLE_COLUMNS,
            resourceClass: AdKeywordResource::class,
            metricsAggregator: $this->metricsAggregator,
            requestContext: $this->requestContext,
        );
    }

    public function store(StoreAdKeywordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $adGroupId = (int) $validated['ad_group_id'];
        $adGroup = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdGroup => AdGroup::query()->with('campaign')->find($adGroupId),
        );

        if (! $adGroup instanceof AdGroup || $adGroup->campaign === null) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad group does not belong to current tenant', 422);
        }

        if (! $this->scopeGuard->allowsAdGroup($user, $adGroup)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        if (isset($validated['campaign_id']) && (int) $validated['campaign_id'] !== (int) $adGroup->campaign_id) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Campaign does not match selected ad group', 422);
        }
        if (isset($validated['ad_account_id']) && (int) $validated['ad_account_id'] !== (int) $adGroup->ad_account_id) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Ad account does not match selected ad group', 422);
        }

        $bidErrors = $this->ruleValidator->validateBid(
            campaignType: $adGroup->campaign->campaign_type,
            targetingType: $adGroup->campaign->targeting_type,
            bid: $validated['bid'],
            tenantId: $tenantId,
        );

        if ($bidErrors !== []) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $bidErrors[0], 422, ['errors' => ['bid' => $bidErrors]]);
        }

        $keyword = AdKeyword::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => (int) $adGroup->ad_account_id,
            'campaign_id' => (int) $adGroup->campaign_id,
            'ad_group_id' => (int) $adGroup->id,
            'external_id' => 'WM-KWD-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12)),
            'keyword_text' => $validated['keyword_text'],
            'match_type' => $validated['match_type'],
            'bid' => $this->metricsCalculator->normalizeDecimal($validated['bid'], 4),
            'status' => $validated['status'] ?? 'enabled',
            'sync_state' => 'pending',
            'sync_error' => null,
        ]);

        try {
            $result = $this->mutationService->syncCreated(
                entity: $keyword,
                adAccountId: (int) $adGroup->ad_account_id,
                entityType: 'keyword',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);
        $this->attachMetricsToModel($fresh, 'keyword', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdKeywordResource($fresh))->resolve($request),
            201,
        );
    }

    public function show(Request $request, string $keyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedKeyword($user, $keyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $this->attachMetricsToModel($resolved, 'keyword', $request, $this->metricsAggregator, $this->requestContext);

        return ApiResponse::success((new AdKeywordResource($resolved))->resolve($request));
    }

    public function update(UpdateAdKeywordRequest $request, string $keyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedKeyword($user, $keyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'keyword',
                attributesToSave: $request->validated(),
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);
        $this->attachMetricsToModel($fresh, 'keyword', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdKeywordResource($fresh))->resolve($request),
        );
    }

    public function destroy(Request $request, string $keyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedKeyword($user, $keyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'ads',
            action: 'delete_keyword',
            auditableType: AdKeyword::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function inline(InlineAdEntityRequest $request, string $keyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedKeyword($user, $keyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $field = (string) $validated['field'];
        $value = $validated['value'];

        $attributes = match ($field) {
            'status' => is_string($value) && in_array($value, ['enabled', 'paused'], true)
                ? ['status' => $value]
                : throw ValidationException::withMessages(['value' => ['Invalid keyword status.']]),
            'bid' => is_numeric($value)
                ? ['bid' => $value]
                : throw ValidationException::withMessages(['value' => ['bid must be numeric.']]),
            'match_type' => is_string($value) && in_array($value, ['exact', 'phrase', 'broad'], true)
                ? ['match_type' => $value]
                : throw ValidationException::withMessages(['value' => ['Invalid keyword match type.']]),
            'keyword_text' => is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= 255
                ? ['keyword_text' => trim($value)]
                : throw ValidationException::withMessages(['value' => ['keyword_text must be a non-empty string up to 255 characters.']]),
            default => throw ValidationException::withMessages(['field' => ["Inline edit field '{$field}' is not supported for keywords."]]),
        };

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'keyword',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: [
                    ...$this->buildSyncOptions($request, $this->requestContext),
                    'audit_action' => "inline_update_keyword_{$field}",
                ],
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);
        $this->attachMetricsToModel($fresh, 'keyword', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdKeywordResource($fresh))->resolve($request),
        );
    }

    public function retrySync(Request $request, string $keyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedKeyword($user, $keyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->retrySync(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'keyword',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);
        $this->attachMetricsToModel($fresh, 'keyword', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdKeywordResource($fresh))->resolve($request),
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
                entityType: 'keywords',
                payload: $validated,
                idempotencyKey: $idempotencyKey,
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        return ApiResponse::success($response['data'], 'ok', $response['http_status']);
    }

    private function findScopedKeyword(User $user, string $rawKeywordId): AdKeyword|JsonResponse
    {
        return $this->findScopedModel(
            user: $user,
            rawId: $rawKeywordId,
            modelClass: AdKeyword::class,
            relations: ['adAccount', 'campaign', 'adGroup'],
            scopeCheck: fn (User $u, AdKeyword $kw): bool => $this->scopeGuard->allowsAdKeyword($u, $kw),
            dataScopeResolver: $this->dataScopeResolver,
            notFoundMessage: 'Keyword not found',
        );
    }
}
