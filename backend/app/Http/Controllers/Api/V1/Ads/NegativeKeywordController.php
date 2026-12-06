<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Ads;

use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\Ads\AdEntityMutationService;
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
use App\Http\Requests\Ads\StoreAdNegativeKeywordRequest;
use App\Http\Requests\Ads\UpdateAdNegativeKeywordRequest;
use App\Http\Resources\Ads\AdNegativeKeywordResource;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdNegativeKeyword;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class NegativeKeywordController extends Controller
{
    use HandlesAdControllerHelpers;

    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'keyword_text',
        'match_type',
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
        private readonly AdEntityMutationService $mutationService,
        private readonly BulkAdMutationService $bulkMutationService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AdNegativeKeyword::query()->with(['adAccount', 'campaign', 'adGroup']);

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

        $level = $request->query('level');
        if (is_string($level)) {
            if (strtolower(trim($level)) === 'campaign') {
                $query->whereNull('ad_group_id');
            } elseif (strtolower(trim($level)) === 'ad_group') {
                $query->whereNotNull('ad_group_id');
            }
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

        $rawSortBy = is_string($request->query('sort_by')) ? trim((string) $request->query('sort_by')) : '';
        $sortBy = in_array($rawSortBy, self::SORTABLE_COLUMNS, true) ? $rawSortBy : 'id';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'desc'
            ? 'desc'
            : 'asc';

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);

        return ApiResponse::success([
            'items' => AdNegativeKeywordResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreAdNegativeKeywordRequest $request): JsonResponse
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

        $adGroupId = null;
        if (isset($validated['ad_group_id']) && $validated['ad_group_id'] !== null) {
            $adGroupId = (int) $validated['ad_group_id'];
            $adGroup = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdGroup => AdGroup::query()->find($adGroupId),
            );

            if (! $adGroup instanceof AdGroup || (int) $adGroup->campaign_id !== (int) $campaign->id) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad group does not belong to selected campaign', 422);
            }

            if (! $this->scopeGuard->allowsAdGroup($user, $adGroup)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $negativeKeyword = AdNegativeKeyword::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => (int) $campaign->ad_account_id,
            'campaign_id' => (int) $campaign->id,
            'ad_group_id' => $adGroupId,
            'external_id' => 'WM-NGK-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12)),
            'keyword_text' => $validated['keyword_text'],
            'match_type' => $validated['match_type'],
            'status' => $validated['status'] ?? 'enabled',
            'sync_state' => 'pending',
            'sync_error' => null,
        ]);

        try {
            $result = $this->mutationService->syncCreated(
                entity: $negativeKeyword,
                adAccountId: (int) $campaign->ad_account_id,
                entityType: 'negative_keyword',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdNegativeKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);

        return $this->respondFromMutationResult(
            $result,
            (new AdNegativeKeywordResource($fresh))->resolve($request),
            201,
        );
    }

    public function show(Request $request, string $negativeKeyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedNegativeKeyword($user, $negativeKeyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new AdNegativeKeywordResource($resolved))->resolve($request));
    }

    public function update(UpdateAdNegativeKeywordRequest $request, string $negativeKeyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedNegativeKeyword($user, $negativeKeyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'negative_keyword',
                attributesToSave: $request->validated(),
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdNegativeKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);

        return $this->respondFromMutationResult(
            $result,
            (new AdNegativeKeywordResource($fresh))->resolve($request),
        );
    }

    public function destroy(Request $request, string $negativeKeyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedNegativeKeyword($user, $negativeKeyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'ads',
            action: 'delete_negative_keyword',
            auditableType: AdNegativeKeyword::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function inline(InlineAdEntityRequest $request, string $negativeKeyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedNegativeKeyword($user, $negativeKeyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $field = (string) $validated['field'];
        $value = $validated['value'];

        $attributes = match ($field) {
            'status' => is_string($value) && in_array($value, ['enabled', 'paused'], true)
                ? ['status' => $value]
                : throw ValidationException::withMessages(['value' => ['Invalid negative keyword status.']]),
            'match_type' => is_string($value) && in_array($value, ['negative_exact', 'negative_phrase'], true)
                ? ['match_type' => $value]
                : throw ValidationException::withMessages(['value' => ['Invalid negative keyword match type.']]),
            'keyword_text' => is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= 255
                ? ['keyword_text' => trim($value)]
                : throw ValidationException::withMessages(['value' => ['keyword_text must be a non-empty string up to 255 characters.']]),
            default => throw ValidationException::withMessages(['field' => ["Inline edit field '{$field}' is not supported for negative keywords."]]),
        };

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'negative_keyword',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: [
                    ...$this->buildSyncOptions($request, $this->requestContext),
                    'audit_action' => "inline_update_negative_keyword_{$field}",
                ],
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdNegativeKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);

        return $this->respondFromMutationResult(
            $result,
            (new AdNegativeKeywordResource($fresh))->resolve($request),
        );
    }

    public function retrySync(Request $request, string $negativeKeyword): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedNegativeKeyword($user, $negativeKeyword);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->retrySync(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'negative_keyword',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdNegativeKeyword $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup']);

        return $this->respondFromMutationResult(
            $result,
            (new AdNegativeKeywordResource($fresh))->resolve($request),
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
                entityType: 'negative_keywords',
                payload: $validated,
                idempotencyKey: $idempotencyKey,
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        return ApiResponse::success($response['data'], 'ok', $response['http_status']);
    }

    private function findScopedNegativeKeyword(User $user, string $rawId): AdNegativeKeyword|JsonResponse
    {
        return $this->findScopedModel(
            user: $user,
            rawId: $rawId,
            modelClass: AdNegativeKeyword::class,
            relations: ['adAccount', 'campaign', 'adGroup'],
            scopeCheck: fn (User $u, AdNegativeKeyword $kw): bool => $this->scopeGuard->allowsAdNegativeKeyword($u, $kw),
            dataScopeResolver: $this->dataScopeResolver,
            notFoundMessage: 'Negative keyword not found',
        );
    }
}
