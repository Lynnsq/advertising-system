<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Domain\AdPlatform\RetailReadinessEvaluator;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Audit\AuditLogger;
use App\Domain\Automation\BuyBoxGuardService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\CheckCatalogReadinessRequest;
use App\Http\Requests\Catalog\PatrolBuyBoxGuardRequest;
use App\Http\Requests\Catalog\UpdateCatalogGuardRequest;
use App\Http\Resources\Catalog\CatalogProductResource;
use App\Models\CatalogProduct;
use App\Models\Store;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CatalogProductController extends Controller
{
    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'item_id',
        'sku',
        'title',
        'price',
        'inventory_qty',
        'organic_rank',
        'rating',
        'review_count',
        'listing_score',
        'last_checked_at',
        'created_at',
    ];

    public function __construct(
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly TenantContext $tenantContext,
        private readonly RetailReadinessEvaluator $readinessEvaluator,
        private readonly BuyBoxGuardService $buyBoxGuard,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = CatalogProduct::query()
            ->with('store')
            ->withCount([
                'adItems as active_ad_items_count' => static fn ($q) => $q->where('status', 'enabled'),
                'adItems as guard_paused_ad_items_count' => static fn ($q) => $q->where('status', 'paused')->where('paused_by_guard', true),
            ]);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('item_id', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhere('brand', 'like', $term)
                    ->orWhere('category_name', 'like', $term);
            });
        }

        $storeId = $request->query('store_id');
        if (is_numeric($storeId) && (int) $storeId > 0) {
            $query->where('store_id', (int) $storeId);
        }

        $marketplace = $request->query('marketplace');
        if (is_string($marketplace) && trim($marketplace) !== '') {
            $mp = strtoupper(trim($marketplace));
            $query->whereHas('store', static function ($sub) use ($mp): void {
                $sub->where('marketplace', $mp);
            });
        }

        $stockStatus = $request->query('stock_status');
        if (is_string($stockStatus) && trim($stockStatus) !== '') {
            $query->where('stock_status', strtolower(trim($stockStatus)));
        }

        $hasBuyBox = $this->parseBool($request->query('has_buy_box'));
        if ($hasBuyBox !== null) {
            $query->where('has_buy_box', $hasBuyBox);
        }

        $retailReady = $this->parseBool($request->query('retail_ready'));
        if ($retailReady !== null) {
            $query->where('retail_ready', $retailReady);
        }

        $top128Only = $this->parseBool($request->query('top_128_only'));
        if ($top128Only === true) {
            $query->whereNotNull('organic_rank')->where('organic_rank', '<=', 128);
        } elseif ($top128Only === false) {
            $query->where(static function ($sub): void {
                $sub->whereNull('organic_rank')->orWhere('organic_rank', '>', 128);
            });
        }

        $searchIngridEligible = $this->parseBool($request->query('search_ingrid_eligible'));
        if ($searchIngridEligible === true) {
            $query->where('stock_status', 'in_stock')
                ->where('has_buy_box', true)
                ->whereNotNull('organic_rank')
                ->where('organic_rank', '<=', 128)
                ->where('category_match', true);
        } elseif ($searchIngridEligible === false) {
            $query->where(static function ($sub): void {
                $sub->where('stock_status', '!=', 'in_stock')
                    ->orWhere('has_buy_box', false)
                    ->orWhereNull('organic_rank')
                    ->orWhere('organic_rank', '>', 128)
                    ->orWhere('category_match', false);
            });
        }

        $brand = $request->query('brand');
        if (is_string($brand) && trim($brand) !== '') {
            $query->where('brand', 'like', '%'.trim($brand).'%');
        }

        $productLine = $request->query('product_line');
        if (is_string($productLine) && trim($productLine) !== '') {
            $query->where('product_line', 'like', '%'.trim($productLine).'%');
        }

        $rawSortBy = $request->query('sort_by');
        $sortBy = is_string($rawSortBy) && in_array(trim($rawSortBy), self::SORTABLE_COLUMNS, true)
            ? trim($rawSortBy)
            : 'id';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'desc'
            ? 'desc'
            : 'asc';

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);

        return ApiResponse::success([
            'items' => CatalogProductResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function checkReadiness(CheckCatalogReadinessRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $productIds = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            (array) ($validated['product_ids'] ?? []),
        )));
        $storeId = isset($validated['store_id']) && $validated['store_id'] !== null
            ? (int) $validated['store_id']
            : null;
        $itemIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), (array) ($validated['item_ids'] ?? [])),
            static fn (string $v): bool => $v !== '',
        )));

        if ($storeId !== null) {
            $store = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?Store => Store::query()->find($storeId),
            );
            if (! $store instanceof Store) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected store does not belong to current tenant', 422);
            }
            if (! $this->dataScopeResolver->allowsStore($user, $store)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        if ($productIds !== []) {
            /** @var EloquentCollection<int, CatalogProduct> $products */
            $products = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): EloquentCollection => CatalogProduct::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->get(),
            );

            if ($products->count() !== count($productIds)) {
                return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Catalog product not found', 404);
            }

            foreach ($products as $product) {
                if (! $this->scopeGuard->allowsCatalogProduct($user, $product)) {
                    return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
                }
            }
        } else {
            $query = CatalogProduct::query()->orderBy('id');
            if ($storeId !== null) {
                $query->where('store_id', $storeId);
            }
            if ($itemIds !== []) {
                $query->whereIn('item_id', $itemIds);
            }
            $products = $query->get();
        }

        $now = Carbon::now('UTC');
        $items = [];

        foreach ($products as $product) {
            $verdict = $this->readinessEvaluator->evaluate($product);

            $product->forceFill([
                'retail_ready' => $verdict['retail_ready'],
                'last_checked_at' => $now,
            ])->save();

            $items[] = [
                'product_id' => (int) $product->id,
                'item_id' => $product->item_id,
                'sku' => $product->sku,
                'readiness' => $verdict,
            ];
        }

        $payload = ['items' => $items];
        if (count($items) === 1) {
            $payload['verdict'] = $items[0]['readiness'];
        }

        return ApiResponse::success($payload);
    }

    public function updateGuard(UpdateCatalogGuardRequest $request, string $catalogProduct): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCatalogProduct($user, $catalogProduct);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $runGuardNow = (bool) ($validated['run_guard_now'] ?? false);
        unset($validated['run_guard_now']);

        $before = $resolved->toArray();
        $previousStockStatus = (string) $resolved->stock_status;
        $previousHasBuyBox = (bool) $resolved->has_buy_box;

        $updates = $validated;
        if (isset($updates['stock_status']) || isset($updates['has_buy_box']) || isset($updates['inventory_qty'])) {
            $candidate = [
                ...$resolved->toArray(),
                ...$updates,
            ];
            $verdict = $this->readinessEvaluator->evaluate($candidate);
            $updates['retail_ready'] = $verdict['retail_ready'];
            $updates['last_checked_at'] = Carbon::now('UTC');
        }

        $resolved->forceFill($updates)->save();
        $fresh = $resolved->fresh('store') ?? $resolved;

        $this->auditLogger->log(
            module: 'catalog',
            action: 'update_product_guard',
            auditableType: CatalogProduct::class,
            auditableId: $fresh->id,
            before: $before,
            after: $fresh->toArray(),
            actorType: 'human',
            executionStatus: 'success',
            tenantId: (int) $this->tenantContext->tenantId(),
        );

        $stockOrBuyBoxChanged = ((string) $fresh->stock_status !== $previousStockStatus)
            || ((bool) $fresh->has_buy_box !== $previousHasBuyBox);

        if ($runGuardNow || ($stockOrBuyBoxChanged && (bool) $fresh->auto_pause_on_stockout)) {
            $outcome = $this->buyBoxGuard->evaluateProduct($fresh, $user, false);
            $fresh = $fresh->fresh('store') ?? $fresh;
            $fresh->setAttribute('guard_execution', $this->buyBoxGuard->wrapOutcomeAsPatrolResult($outcome));
        }

        $fresh->loadCount([
            'adItems as active_ad_items_count' => static fn ($q) => $q->where('status', 'enabled'),
            'adItems as guard_paused_ad_items_count' => static fn ($q) => $q->where('status', 'paused')->where('paused_by_guard', true),
        ]);

        return ApiResponse::success((new CatalogProductResource($fresh))->resolve($request));
    }

    public function patrolGuard(PatrolBuyBoxGuardRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        if (! $dryRun && ! $user->is_platform_admin && ! $user->can('catalog.products.manage')) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient permission to execute Buy Box guard patrol', 403);
        }

        $storeId = isset($validated['store_id']) && $validated['store_id'] !== null
            ? (int) $validated['store_id']
            : null;

        $productIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, (array) ($validated['product_ids'] ?? [])),
            static fn (int $id): bool => $id > 0,
        )));

        if ($storeId !== null) {
            $store = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?Store => Store::query()->find($storeId),
            );
            if (! $store instanceof Store) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected store does not belong to current tenant', 422);
            }
            if (! $this->dataScopeResolver->allowsStore($user, $store)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        if ($productIds !== []) {
            /** @var EloquentCollection<int, CatalogProduct> $products */
            $products = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): EloquentCollection => CatalogProduct::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->get(),
            );

            if ($products->count() !== count($productIds)) {
                return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Catalog product not found', 404);
            }

            foreach ($products as $product) {
                if (! $this->scopeGuard->allowsCatalogProduct($user, $product)) {
                    return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
                }
            }
        }

        $result = $this->buyBoxGuard->patrolForTenant(
            tenantId: $tenantId,
            actor: $user,
            storeId: $storeId,
            productIds: $productIds !== [] ? $productIds : null,
            dryRun: $dryRun,
        );

        return ApiResponse::success($result);
    }

    private function findScopedCatalogProduct(User $user, string $rawProductId): CatalogProduct|JsonResponse
    {
        if (! ctype_digit($rawProductId) || (int) $rawProductId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Catalog product not found', 404);
        }

        $productId = (int) $rawProductId;

        $record = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?CatalogProduct => CatalogProduct::query()->with('store')->find($productId),
        );

        if (! $record instanceof CatalogProduct) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Catalog product not found', 404);
        }

        if (! $this->scopeGuard->allowsCatalogProduct($user, $record)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $record;
    }

    private function parseBool(mixed $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_bool($raw)) {
            return $raw;
        }

        if (is_numeric($raw)) {
            return (int) $raw === 1;
        }

        if (is_string($raw)) {
            $lower = strtolower(trim($raw));
            if (in_array($lower, ['true', '1', 'yes'], true)) {
                return true;
            }
            if (in_array($lower, ['false', '0', 'no'], true)) {
                return false;
            }
        }

        return null;
    }
}
