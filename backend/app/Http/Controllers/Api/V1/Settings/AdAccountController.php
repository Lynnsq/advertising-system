<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreAdAccountRequest;
use App\Http\Requests\Settings\UpdateAdAccountRequest;
use App\Http\Resources\Settings\AdAccountResource;
use App\Models\AdAccount;
use App\Models\Store;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdAccountController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AdAccount::query()->with(['platform', 'store', 'credential', 'owner']);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('external_id', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhere('brand', 'like', $term)
                    ->orWhere('product_line', 'like', $term);
            });
        }

        $platformId = $request->query('platform_id');
        if (is_numeric($platformId) && (int) $platformId > 0) {
            $query->where('platform_id', (int) $platformId);
        }

        $storeId = $request->query('store_id');
        if (is_numeric($storeId) && (int) $storeId > 0) {
            $query->where('store_id', (int) $storeId);
        }

        $marketplace = $request->query('marketplace');
        if (is_string($marketplace) && trim($marketplace) !== '') {
            $query->where('marketplace', strtoupper(trim($marketplace)));
        }

        $accountType = $request->query('account_type') ?? $request->query('seller_type');
        if (is_string($accountType) && trim($accountType) !== '') {
            $query->where('account_type', trim($accountType));
        }

        $brand = $request->query('brand');
        if (is_string($brand) && trim($brand) !== '') {
            $query->where('brand', 'like', '%'.trim($brand).'%');
        }

        $ownerUserId = $request->query('owner_user_id');
        if (is_numeric($ownerUserId) && (int) $ownerUserId > 0) {
            $query->where('owner_user_id', (int) $ownerUserId);
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => AdAccountResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreAdAccountRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $storeId = (int) $validated['store_id'];
        $store = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?Store => Store::query()->find($storeId),
        );

        if (! $store instanceof Store) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected store does not belong to current tenant', 422);
        }

        if (! $this->dataScopeResolver->allowsStore($user, $store)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
        if (! $scope->isAll() && $scope->platformIds !== [] && ! in_array((int) $validated['platform_id'], $scope->platformIds, true)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        $adAccount = AdAccount::query()->create([
            'tenant_id' => $tenantId,
            'platform_id' => (int) $validated['platform_id'],
            'store_id' => $storeId,
            'credential_id' => $validated['credential_id'] ?? null,
            'external_id' => $validated['external_id'],
            'name' => $validated['name'],
            'account_type' => $validated['account_type'],
            'brand' => $validated['brand'] ?? null,
            'product_line' => $validated['product_line'] ?? null,
            'owner_user_id' => $validated['owner_user_id'] ?? null,
            'marketplace' => $validated['marketplace'],
            'currency' => $validated['currency'],
            'timezone' => $validated['timezone'],
            'status' => $validated['status'] ?? 'active',
            'sync_status' => $validated['sync_status'] ?? 'idle',
            'extra_attributes' => $validated['extra_attributes'] ?? null,
        ]);

        $adAccount->load(['platform', 'store', 'credential', 'owner']);

        $this->auditLogger->log(
            module: 'settings',
            action: 'create_ad_account',
            auditableType: AdAccount::class,
            auditableId: $adAccount->id,
            after: $adAccount->toArray(),
        );

        return ApiResponse::success((new AdAccountResource($adAccount))->resolve(), 'ok', 201);
    }

    public function show(Request $request, string $adAccount): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdAccount($user, $adAccount);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new AdAccountResource($resolved))->resolve());
    }

    public function update(UpdateAdAccountRequest $request, string $adAccount): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdAccount($user, $adAccount);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();

        if (isset($validated['store_id'])) {
            $targetStoreId = (int) $validated['store_id'];
            $targetStore = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?Store => Store::query()->find($targetStoreId),
            );

            if (! $targetStore instanceof Store) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected store does not belong to current tenant', 422);
            }

            if (! $this->dataScopeResolver->allowsStore($user, $targetStore)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        if (isset($validated['platform_id'])) {
            $tenantId = (int) $this->tenantContext->tenantId();
            $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
            if (! $scope->isAll() && $scope->platformIds !== [] && ! in_array((int) $validated['platform_id'], $scope->platformIds, true)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $before = $resolved->toArray();

        $resolved->update($validated);
        $fresh = $resolved->fresh(['platform', 'store', 'credential', 'owner']) ?? $resolved;

        $this->auditLogger->log(
            module: 'settings',
            action: 'update_ad_account',
            auditableType: AdAccount::class,
            auditableId: $resolved->id,
            before: $before,
            after: $fresh->toArray(),
        );

        return ApiResponse::success((new AdAccountResource($fresh))->resolve());
    }

    public function destroy(Request $request, string $adAccount): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedAdAccount($user, $adAccount);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $accountId = $resolved->id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'settings',
            action: 'delete_ad_account',
            auditableType: AdAccount::class,
            auditableId: $accountId,
            before: $before,
        );

        return ApiResponse::success(null, 'ok');
    }

    private function findScopedAdAccount(User $user, string $rawAccountId): AdAccount|JsonResponse
    {
        if (! ctype_digit($rawAccountId) || (int) $rawAccountId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Ad account not found', 404);
        }

        $accountId = (int) $rawAccountId;

        $record = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::query()
                ->with(['platform', 'store', 'credential', 'owner'])
                ->find($accountId),
        );

        if (! $record instanceof AdAccount) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Ad account not found', 404);
        }

        if (! $this->dataScopeResolver->allowsAdAccount($user, $record)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $record;
    }
}
