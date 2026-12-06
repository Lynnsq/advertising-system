<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreStoreRequest;
use App\Http\Requests\Settings\UpdateStoreRequest;
use App\Http\Resources\Settings\StoreResource;
use App\Models\Store;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Store::query()->with('platform');

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('code', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhere('seller_id', 'like', $term);
            });
        }

        $platformId = $request->query('platform_id');
        if (is_numeric($platformId) && (int) $platformId > 0) {
            $query->where('platform_id', (int) $platformId);
        }

        $marketplace = $request->query('marketplace');
        if (is_string($marketplace) && trim($marketplace) !== '') {
            $query->where('marketplace', strtoupper(trim($marketplace)));
        }

        $sellerType = $request->query('seller_type') ?? $request->query('account_type');
        if (is_string($sellerType) && trim($sellerType) !== '') {
            $query->where('seller_type', trim($sellerType));
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => StoreResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreStoreRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
        if (! $scope->isAll() && $scope->platformIds !== [] && ! in_array((int) $validated['platform_id'], $scope->platformIds, true)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        $store = Store::query()->create([
            'tenant_id' => $tenantId,
            'platform_id' => (int) $validated['platform_id'],
            'code' => $validated['code'],
            'name' => $validated['name'],
            'marketplace' => $validated['marketplace'],
            'seller_type' => $validated['seller_type'],
            'seller_id' => $validated['seller_id'] ?? null,
            'currency' => $validated['currency'],
            'timezone' => $validated['timezone'],
            'status' => $validated['status'] ?? 'active',
        ]);

        $store->load('platform');

        $this->auditLogger->log(
            module: 'settings',
            action: 'create_store',
            auditableType: Store::class,
            auditableId: $store->id,
            after: $store->toArray(),
        );

        return ApiResponse::success((new StoreResource($store))->resolve(), 'ok', 201);
    }

    public function show(Request $request, string $store): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedStore($user, $store);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new StoreResource($resolved))->resolve());
    }

    public function update(UpdateStoreRequest $request, string $store): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedStore($user, $store);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();

        if (isset($validated['platform_id'])) {
            $tenantId = (int) $this->tenantContext->tenantId();
            $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
            if (! $scope->isAll() && $scope->platformIds !== [] && ! in_array((int) $validated['platform_id'], $scope->platformIds, true)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $before = $resolved->toArray();

        $resolved->update($validated);
        $fresh = $resolved->fresh(['platform']) ?? $resolved;

        $this->auditLogger->log(
            module: 'settings',
            action: 'update_store',
            auditableType: Store::class,
            auditableId: $resolved->id,
            before: $before,
            after: $fresh->toArray(),
        );

        return ApiResponse::success((new StoreResource($fresh))->resolve());
    }

    public function destroy(Request $request, string $store): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedStore($user, $store);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $hasAdAccounts = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): bool => $resolved->adAccounts()->exists(),
        );

        if ($hasAdAccounts) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Cannot delete store while ad accounts are still attached',
                409,
            );
        }

        $before = $resolved->toArray();
        $storeId = $resolved->id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'settings',
            action: 'delete_store',
            auditableType: Store::class,
            auditableId: $storeId,
            before: $before,
        );

        return ApiResponse::success(null, 'ok');
    }

    private function findScopedStore(User $user, string $rawStoreId): Store|JsonResponse
    {
        if (! ctype_digit($rawStoreId) || (int) $rawStoreId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Store not found', 404);
        }

        $storeId = (int) $rawStoreId;

        $record = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?Store => Store::query()->with('platform')->find($storeId),
        );

        if (! $record instanceof Store) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Store not found', 404);
        }

        if (! $this->dataScopeResolver->allowsStore($user, $record)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $record;
    }
}
