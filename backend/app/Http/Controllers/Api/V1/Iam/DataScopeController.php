<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Iam;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Iam\UpsertDataScopeRequest;
use App\Http\Resources\Iam\DataScopeResource;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdPlatform;
use App\Models\CatalogProduct;
use App\Models\DataPermissionScope;
use App\Models\Department;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class DataScopeController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();

        $query = DataPermissionScope::query();

        $subjectType = $request->query('subject_type');
        if (is_string($subjectType) && trim($subjectType) !== '') {
            $query->where('subject_type', trim($subjectType));
        }

        $subjectId = $request->query('subject_id');
        if (is_numeric($subjectId) && (int) $subjectId > 0) {
            $query->where('subject_id', (int) $subjectId);
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy('id')->paginate($perPage);

        $this->attachSubjectNames($tenantId, $paginator->items());

        return ApiResponse::success([
            'items' => DataScopeResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'options' => $this->buildOptions($tenantId),
        ]);
    }

    public function upsert(UpsertDataScopeRequest $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $subjectType = (string) $validated['subject_type'];
        $subjectId = (int) $validated['subject_id'];
        $scopeMode = (string) $validated['scope_mode'];

        $subjectName = $this->resolveAndValidateSubject($tenantId, $subjectType, $subjectId);

        if ($scopeMode === 'all') {
            $platformIds = null;
            $storeIds = null;
            $adAccountIds = null;
            $skuList = null;
            $campaignIds = null;
        } else {
            $platformIds = $this->normalizeIntList($validated['platform_ids'] ?? null);
            $storeIds = $this->normalizeIntList($validated['store_ids'] ?? null);
            $adAccountIds = $this->normalizeIntList($validated['ad_account_ids'] ?? null);
            $skuList = $this->normalizeStringList($validated['sku_list'] ?? null);
            $campaignIds = $this->normalizeIntList($validated['campaign_ids'] ?? null);

            $this->validateScopeTargets($platformIds, $storeIds, $adAccountIds, $campaignIds);
        }

        $existing = DataPermissionScope::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->first();
        $before = $existing?->toArray();

        /** @var DataPermissionScope $scope */
        $scope = DataPermissionScope::query()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ],
            [
                'scope_mode' => $scopeMode,
                'platform_ids' => $platformIds,
                'store_ids' => $storeIds,
                'ad_account_ids' => $adAccountIds,
                'sku_list' => $skuList,
                'campaign_ids' => $campaignIds,
            ],
        );

        $scope->setAttribute('subject_name', $subjectName);

        $this->auditLogger->log(
            module: 'iam',
            action: 'upsert_data_scope',
            auditableType: DataPermissionScope::class,
            auditableId: $scope->id,
            before: $before,
            after: $scope->toArray(),
        );

        return ApiResponse::success((new DataScopeResource($scope))->resolve());
    }

    private function resolveAndValidateSubject(int $tenantId, string $subjectType, int $subjectId): string
    {
        if ($subjectType === 'role') {
            $role = Role::query()
                ->where('tenant_id', $tenantId)
                ->find($subjectId);

            if (! $role instanceof Role) {
                throw ValidationException::withMessages([
                    'subject_id' => ['Selected role does not exist in current tenant.'],
                ]);
            }

            return $role->display_name !== null && $role->display_name !== ''
                ? $role->display_name
                : $role->name;
        }

        if ($subjectType === 'department') {
            $department = Department::query()->find($subjectId);

            if (! $department instanceof Department) {
                throw ValidationException::withMessages([
                    'subject_id' => ['Selected department does not exist in current tenant.'],
                ]);
            }

            return $department->name;
        }

        $user = User::query()->find($subjectId);

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'subject_id' => ['Selected user does not exist in current tenant.'],
            ]);
        }

        return $user->name;
    }

    /**
     * @param  list<int>  $platformIds
     * @param  list<int>  $storeIds
     * @param  list<int>  $adAccountIds
     * @param  list<int>  $campaignIds
     */
    private function validateScopeTargets(array $platformIds, array $storeIds, array $adAccountIds, array $campaignIds): void
    {
        if ($platformIds !== [] && AdPlatform::query()->whereIn('id', $platformIds)->count() !== count($platformIds)) {
            throw ValidationException::withMessages([
                'platform_ids' => ['One or more selected platforms do not exist.'],
            ]);
        }

        $this->dataScopeResolver->withoutAdDataScope(function () use ($storeIds, $adAccountIds, $campaignIds): void {
            if ($storeIds !== [] && Store::query()->whereIn('id', $storeIds)->count() !== count($storeIds)) {
                throw ValidationException::withMessages([
                    'store_ids' => ['One or more selected stores do not belong to current tenant.'],
                ]);
            }

            if ($adAccountIds !== [] && AdAccount::query()->whereIn('id', $adAccountIds)->count() !== count($adAccountIds)) {
                throw ValidationException::withMessages([
                    'ad_account_ids' => ['One or more selected ad accounts do not belong to current tenant.'],
                ]);
            }

            if ($campaignIds !== [] && AdCampaign::query()->whereIn('id', $campaignIds)->count() !== count($campaignIds)) {
                throw ValidationException::withMessages([
                    'campaign_ids' => ['One or more selected campaigns do not belong to current tenant.'],
                ]);
            }
        });
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private function attachSubjectNames(int $tenantId, array $items): void
    {
        $roleIds = [];
        $departmentIds = [];
        $userIds = [];

        foreach ($items as $item) {
            if (! $item instanceof DataPermissionScope) {
                continue;
            }

            match ($item->subject_type) {
                'role' => $roleIds[] = (int) $item->subject_id,
                'department' => $departmentIds[] = (int) $item->subject_id,
                'user' => $userIds[] = (int) $item->subject_id,
                default => null,
            };
        }

        $roleMap = $roleIds !== []
            ? Role::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', array_values(array_unique($roleIds)))
                ->get(['id', 'name', 'display_name'])
                ->mapWithKeys(static fn (Role $role): array => [
                    (int) $role->id => ($role->display_name !== null && $role->display_name !== '' ? $role->display_name : $role->name),
                ])
                ->all()
            : [];

        $departmentMap = $departmentIds !== []
            ? Department::query()
                ->whereIn('id', array_values(array_unique($departmentIds)))
                ->pluck('name', 'id')
                ->mapWithKeys(static fn (string $name, int|string $id): array => [(int) $id => $name])
                ->all()
            : [];

        $userMap = $userIds !== []
            ? User::query()
                ->whereIn('id', array_values(array_unique($userIds)))
                ->pluck('name', 'id')
                ->mapWithKeys(static fn (string $name, int|string $id): array => [(int) $id => $name])
                ->all()
            : [];

        foreach ($items as $item) {
            if (! $item instanceof DataPermissionScope) {
                continue;
            }

            $subjectId = (int) $item->subject_id;
            $name = match ($item->subject_type) {
                'role' => $roleMap[$subjectId] ?? null,
                'department' => $departmentMap[$subjectId] ?? null,
                'user' => $userMap[$subjectId] ?? null,
                default => null,
            };

            $item->setAttribute('subject_name', $name);
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function buildOptions(int $tenantId): array
    {
        $platforms = AdPlatform::query()
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'is_enabled'])
            ->map(static fn (AdPlatform $platform): array => [
                'id' => (int) $platform->id,
                'code' => $platform->code,
                'name' => $platform->name,
                'is_enabled' => (bool) $platform->is_enabled,
            ])
            ->values()
            ->all();

        [$stores, $adAccounts, $campaigns, $skus] = $this->dataScopeResolver->withoutAdDataScope(static function (): array {
            $storeRows = Store::query()
                ->orderBy('id')
                ->get(['id', 'platform_id', 'code', 'name', 'marketplace', 'seller_type', 'status'])
                ->map(static fn (Store $store): array => [
                    'id' => (int) $store->id,
                    'platform_id' => (int) $store->platform_id,
                    'code' => $store->code,
                    'name' => $store->name,
                    'marketplace' => $store->marketplace,
                    'seller_type' => $store->seller_type,
                    'status' => $store->status,
                ])
                ->values()
                ->all();

            $accountRows = AdAccount::query()
                ->orderBy('id')
                ->get(['id', 'platform_id', 'store_id', 'external_id', 'name', 'account_type', 'marketplace', 'status'])
                ->map(static fn (AdAccount $account): array => [
                    'id' => (int) $account->id,
                    'platform_id' => (int) $account->platform_id,
                    'store_id' => (int) $account->store_id,
                    'external_id' => $account->external_id,
                    'name' => $account->name,
                    'account_type' => $account->account_type,
                    'marketplace' => $account->marketplace,
                    'status' => $account->status,
                ])
                ->values()
                ->all();

            $campaignRows = AdCampaign::query()
                ->orderBy('id')
                ->get(['id', 'external_id', 'name', 'campaign_type', 'ad_account_id', 'status'])
                ->map(static fn (AdCampaign $campaign): array => [
                    'id' => (int) $campaign->id,
                    'external_id' => $campaign->external_id,
                    'name' => $campaign->name,
                    'campaign_type' => $campaign->campaign_type,
                    'ad_account_id' => (int) $campaign->ad_account_id,
                    'status' => $campaign->status,
                ])
                ->values()
                ->all();

            $skuRows = CatalogProduct::query()
                ->orderBy('sku')
                ->orderBy('id')
                ->get(['sku', 'title', 'brand', 'store_id'])
                ->unique('sku')
                ->map(static fn (CatalogProduct $product): array => [
                    'sku' => $product->sku,
                    'title' => $product->title,
                    'brand' => $product->brand,
                    'store_id' => (int) $product->store_id,
                ])
                ->values()
                ->all();

            return [$storeRows, $accountRows, $campaignRows, $skuRows];
        });

        $roles = Role::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get(['id', 'name', 'display_name'])
            ->map(static fn (Role $role): array => [
                'id' => (int) $role->id,
                'name' => $role->name,
                'display_name' => $role->display_name,
            ])
            ->values()
            ->all();

        $departments = Department::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'name'])
            ->map(static fn (Department $department): array => [
                'id' => (int) $department->id,
                'parent_id' => $department->parent_id !== null ? (int) $department->parent_id : null,
                'name' => $department->name,
            ])
            ->values()
            ->all();

        $users = User::query()
            ->orderBy('id')
            ->get(['id', 'department_id', 'name', 'email', 'status'])
            ->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'department_id' => $user->department_id !== null ? (int) $user->department_id : null,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status,
            ])
            ->values()
            ->all();

        return [
            'platforms' => $platforms,
            'stores' => $stores,
            'ad_accounts' => $adAccounts,
            'campaigns' => $campaigns,
            'skus' => $skus,
            'roles' => $roles,
            'departments' => $departments,
            'users' => $users,
        ];
    }

    /**
     * @return list<int>
     */
    private function normalizeIntList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $ints = array_values(array_unique(array_map(
            static fn (mixed $value): int => (int) $value,
            array_filter($values, static fn (mixed $value): bool => is_numeric($value) && (int) $value > 0),
        )));

        sort($ints);

        return $ints;
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $strings = array_values(array_unique(array_filter(
            array_map(static fn (mixed $value): string => trim((string) $value), $values),
            static fn (string $value): bool => $value !== '',
        )));

        sort($strings);

        return $strings;
    }
}
