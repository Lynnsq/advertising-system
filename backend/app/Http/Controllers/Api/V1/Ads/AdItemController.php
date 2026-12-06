<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Ads;

use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\AdPlatform\RetailReadinessEvaluator;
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
use App\Http\Requests\Ads\StoreAdItemRequest;
use App\Http\Requests\Ads\UpdateAdItemRequest;
use App\Http\Resources\Ads\AdItemResource;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\CatalogProduct;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdItemController extends Controller
{
    use HandlesAdControllerHelpers;

    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'item_id',
        'sku',
        'title',
        'bid',
        'status',
        'paused_by_guard',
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
        private readonly RetailReadinessEvaluator $readinessEvaluator,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AdItem::query()->with(['adAccount', 'campaign', 'adGroup', 'catalogProduct.store']);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('item_id', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('title', 'like', $term)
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

        $catalogProductId = $request->query('catalog_product_id');
        if (is_numeric($catalogProductId) && (int) $catalogProductId > 0) {
            $query->where('catalog_product_id', (int) $catalogProductId);
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $syncState = $request->query('sync_state');
        if (is_string($syncState) && trim($syncState) !== '') {
            $query->where('sync_state', trim($syncState));
        }

        $pausedByGuard = $this->parseBoolQuery($request->query('paused_by_guard'));
        if ($pausedByGuard !== null) {
            $query->where('paused_by_guard', $pausedByGuard);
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
            metricEntityType: 'item',
            tableName: 'ad_items',
            sortableModelColumns: self::SORTABLE_COLUMNS,
            resourceClass: AdItemResource::class,
            metricsAggregator: $this->metricsAggregator,
            requestContext: $this->requestContext,
        );
    }

    public function store(StoreAdItemRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $adGroupId = (int) $validated['ad_group_id'];
        $adGroup = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdGroup => AdGroup::query()->with(['campaign', 'adAccount'])->find($adGroupId),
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

        $catalogProduct = null;
        if (isset($validated['catalog_product_id']) && $validated['catalog_product_id'] !== null) {
            $catalogProductId = (int) $validated['catalog_product_id'];
            $catalogProduct = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?CatalogProduct => CatalogProduct::query()->with('store')->find($catalogProductId),
            );

            if (! $catalogProduct instanceof CatalogProduct) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected catalog product does not belong to current tenant', 422);
            }
            if (! $this->scopeGuard->allowsCatalogProduct($user, $catalogProduct)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        } elseif (isset($validated['item_id']) && is_string($validated['item_id']) && $validated['item_id'] !== '' && $adGroup->adAccount !== null) {
            $storeId = (int) $adGroup->adAccount->store_id;
            $itemIdVal = $validated['item_id'];
            $matchedProduct = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?CatalogProduct => CatalogProduct::query()
                    ->with('store')
                    ->where('store_id', $storeId)
                    ->where('item_id', $itemIdVal)
                    ->first(),
            );
            if ($matchedProduct instanceof CatalogProduct && $this->scopeGuard->allowsCatalogProduct($user, $matchedProduct)) {
                $catalogProduct = $matchedProduct;
            }
        }

        $bidRaw = $validated['bid'] ?? null;
        if ($bidRaw !== null && $bidRaw !== '') {
            $bidErrors = $this->ruleValidator->validateBid(
                campaignType: $adGroup->campaign->campaign_type,
                targetingType: $adGroup->campaign->targeting_type,
                bid: $bidRaw,
                tenantId: $tenantId,
            );
            if ($bidErrors !== []) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $bidErrors[0], 422, ['errors' => ['bid' => $bidErrors]]);
            }
        }

        $itemId = is_string($validated['item_id'] ?? null) && $validated['item_id'] !== ''
            ? $validated['item_id']
            : ($catalogProduct?->item_id ?? '');
        $sku = is_string($validated['sku'] ?? null) && $validated['sku'] !== ''
            ? $validated['sku']
            : ($catalogProduct?->sku ?? '');
        $title = is_string($validated['title'] ?? null) && $validated['title'] !== ''
            ? $validated['title']
            : ($catalogProduct?->title ?? $sku);

        if ($itemId === '' || $sku === '') {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'item_id and sku are required when no catalog_product_id is selected', 422);
        }

        $readiness = $catalogProduct instanceof CatalogProduct
            ? $this->readinessEvaluator->evaluate($catalogProduct)
            : null;

        $adItem = AdItem::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => (int) $adGroup->ad_account_id,
            'campaign_id' => (int) $adGroup->campaign_id,
            'ad_group_id' => (int) $adGroup->id,
            'catalog_product_id' => $catalogProduct?->id,
            'external_id' => 'WM-ITM-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12)),
            'item_id' => $itemId,
            'sku' => $sku,
            'title' => $title,
            'bid' => ($bidRaw !== null && $bidRaw !== '') ? $this->metricsCalculator->normalizeDecimal($bidRaw, 4) : null,
            'status' => $validated['status'] ?? 'enabled',
            'paused_by_guard' => false,
            'sync_state' => 'pending',
            'sync_error' => null,
            'extra_attributes' => $readiness !== null
                ? [
                    'retail_ready' => $readiness['retail_ready'],
                    'readiness_level' => $readiness['level'],
                    'search_ingrid_eligible' => $readiness['search_ingrid_eligible'],
                ]
                : null,
        ]);

        try {
            $result = $this->mutationService->syncCreated(
                entity: $adItem,
                adAccountId: (int) $adGroup->ad_account_id,
                entityType: 'item',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup', 'catalogProduct.store']);
        $fresh->setAttribute('computed_readiness', $readiness);
        $this->attachMetricsToModel($fresh, 'item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdItemResource($fresh))->resolve($request),
            201,
        );
    }

    public function show(Request $request, string $adItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdItem($user, $adItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $this->attachMetricsToModel($resolved, 'item', $request, $this->metricsAggregator, $this->requestContext);

        return ApiResponse::success((new AdItemResource($resolved))->resolve($request));
    }

    public function update(UpdateAdItemRequest $request, string $adItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdItem($user, $adItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $attributesToSave = $request->validated();
        if (array_key_exists('status', $attributesToSave)) {
            $attributesToSave['paused_by_guard'] = false;
        }

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'item',
                attributesToSave: $attributesToSave,
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup', 'catalogProduct.store']);
        $this->attachMetricsToModel($fresh, 'item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdItemResource($fresh))->resolve($request),
        );
    }

    public function destroy(Request $request, string $adItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdItem($user, $adItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'ads',
            action: 'delete_item',
            auditableType: AdItem::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function inline(InlineAdEntityRequest $request, string $adItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdItem($user, $adItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $field = (string) $validated['field'];
        $value = $validated['value'];

        $attributes = match ($field) {
            'status' => is_string($value) && in_array($value, ['enabled', 'paused'], true)
                ? ['status' => $value, 'paused_by_guard' => false]
                : throw ValidationException::withMessages(['value' => ['Invalid item status.']]),
            'bid' => ($value === null || $value === '')
                ? ['bid' => null]
                : (is_numeric($value)
                    ? ['bid' => $value]
                    : throw ValidationException::withMessages(['value' => ['bid must be numeric.']])),
            'title' => is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= 255
                ? ['title' => trim($value)]
                : throw ValidationException::withMessages(['value' => ['title must be a non-empty string up to 255 characters.']]),
            default => throw ValidationException::withMessages(['field' => ["Inline edit field '{$field}' is not supported for items."]]),
        };

        $idempotencyKey = $this->requestContext->resolveIdempotencyKey(
            $request,
            is_string($validated['idempotency_key'] ?? null) ? $validated['idempotency_key'] : null,
        );

        try {
            $result = $this->mutationService->inlineUpdate(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'item',
                attributesToSave: $attributes,
                idempotencyKey: $idempotencyKey,
                options: [
                    ...$this->buildSyncOptions($request, $this->requestContext),
                    'audit_action' => "inline_update_item_{$field}",
                ],
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup', 'catalogProduct.store']);
        $this->attachMetricsToModel($fresh, 'item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdItemResource($fresh))->resolve($request),
        );
    }

    public function retrySync(Request $request, string $adItem): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdItem($user, $adItem);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $result = $this->mutationService->retrySync(
                entity: $resolved,
                adAccountId: (int) $resolved->ad_account_id,
                entityType: 'item',
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        /** @var AdItem $fresh */
        $fresh = $result['entity'];
        $fresh->load(['adAccount', 'campaign', 'adGroup', 'catalogProduct.store']);
        $this->attachMetricsToModel($fresh, 'item', $request, $this->metricsAggregator, $this->requestContext);

        return $this->respondFromMutationResult(
            $result,
            (new AdItemResource($fresh))->resolve($request),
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
                entityType: 'items',
                payload: $validated,
                idempotencyKey: $idempotencyKey,
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        if (
            in_array((string) ($validated['action'] ?? ''), ['pause', 'enable'], true)
            && in_array($response['http_status'], [200, 202], true)
        ) {
            $ids = array_values(array_unique(array_filter(
                array_map(static fn (mixed $id): int => (int) $id, (array) ($validated['ids'] ?? [])),
                static fn (int $id): bool => $id > 0,
            )));
            if ($ids !== []) {
                AdItem::query()->whereIn('id', $ids)->update(['paused_by_guard' => false]);
            }
        }

        return ApiResponse::success($response['data'], 'ok', $response['http_status']);
    }

    private function findScopedAdItem(User $user, string $rawAdItemId): AdItem|JsonResponse
    {
        return $this->findScopedModel(
            user: $user,
            rawId: $rawAdItemId,
            modelClass: AdItem::class,
            relations: ['adAccount', 'campaign', 'adGroup', 'catalogProduct.store'],
            scopeCheck: fn (User $u, AdItem $item): bool => $this->scopeGuard->allowsAdItem($u, $item),
            dataScopeResolver: $this->dataScopeResolver,
            notFoundMessage: 'Promoted item not found',
        );
    }
}
