<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\CatalogProduct;
use App\Models\DataPermissionScope;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DataScopeResolver
{
    private int $bypassDepth = 0;

    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function isBypassed(): bool
    {
        return $this->bypassDepth > 0;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withoutAdDataScope(callable $callback): mixed
    {
        $this->bypassDepth++;

        try {
            return $callback();
        } finally {
            $this->bypassDepth--;
        }
    }

    public function resolveForUser(User $user, ?int $tenantId = null): ResolvedDataScope
    {
        if ($user->is_platform_admin) {
            return new ResolvedDataScope(
                mode: 'all',
                source: 'platform_admin',
            );
        }

        $effectiveTenantId = $tenantId ?? $this->tenantContext->tenantId() ?? ($user->tenant_id !== null ? (int) $user->tenant_id : null);

        if ($effectiveTenantId === null) {
            return new ResolvedDataScope(
                mode: 'custom',
                source: 'no_tenant',
            );
        }

        $userScope = DataPermissionScope::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $effectiveTenantId)
            ->where('subject_type', 'user')
            ->where('subject_id', $user->id)
            ->first();

        if ($userScope !== null) {
            return $this->fromScopeModel($userScope, 'user_override');
        }

        $roleIds = $this->resolveUserRoleIdsInTenant($user, $effectiveTenantId);

        /** @var Collection<int, DataPermissionScope> $groupScopes */
        $groupScopes = DataPermissionScope::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $effectiveTenantId)
            ->where(function ($query) use ($user, $roleIds): void {
                $hasCondition = false;

                if ($user->department_id !== null) {
                    $query->where(function ($sub) use ($user): void {
                        $sub->where('subject_type', 'department')
                            ->where('subject_id', $user->department_id);
                    });
                    $hasCondition = true;
                }

                if ($roleIds !== []) {
                    $method = $hasCondition ? 'orWhere' : 'where';
                    $query->{$method}(function ($sub) use ($roleIds): void {
                        $sub->where('subject_type', 'role')
                            ->whereIn('subject_id', $roleIds);
                    });
                    $hasCondition = true;
                }

                if (! $hasCondition) {
                    $query->whereRaw('1 = 0');
                }
            })
            ->get();

        if ($groupScopes->isNotEmpty()) {
            if ($groupScopes->contains(static fn (DataPermissionScope $scope): bool => $scope->scope_mode === 'all')) {
                return new ResolvedDataScope(
                    mode: 'all',
                    source: 'role_department_default',
                );
            }

            return $this->mergeCustomScopes($groupScopes, 'role_department_default');
        }

        if ($this->hasTenantAdminRole($user, $effectiveTenantId)) {
            return new ResolvedDataScope(
                mode: 'all',
                source: 'tenant_admin',
            );
        }

        return new ResolvedDataScope(
            mode: 'all',
            source: 'default_all',
        );
    }

    public function allowsStore(User $user, Store $store): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $store->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->resolveForUser($user, (int) $store->tenant_id);

        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->platformIds !== [] && ! in_array((int) $store->platform_id, $scope->platformIds, true)) {
            return false;
        }

        if ($scope->storeIds !== [] && ! in_array((int) $store->id, $scope->storeIds, true)) {
            return false;
        }

        $tenantId = (int) $store->tenant_id;
        $storeId = (int) $store->id;

        if (($scope->storeIds === [] && $scope->adAccountIds !== []) || $scope->campaignIds !== []) {
            $hasMatchingAccount = $this->withoutAdDataScope(static function () use ($tenantId, $storeId, $scope): bool {
                $query = AdAccount::withoutGlobalScope(TenantScope::class)
                    ->where('tenant_id', $tenantId)
                    ->where('store_id', $storeId);

                if ($scope->adAccountIds !== []) {
                    $query->whereIn('id', $scope->adAccountIds);
                }

                if ($scope->campaignIds !== []) {
                    $query->whereIn('id', static function (QueryBuilder $sub) use ($tenantId, $scope): void {
                        $sub->select('ad_account_id')
                            ->from('ad_campaigns')
                            ->where('tenant_id', $tenantId)
                            ->whereNull('deleted_at')
                            ->whereIn('id', $scope->campaignIds);
                    });
                }

                return $query->exists();
            });

            if (! $hasMatchingAccount) {
                return false;
            }
        }

        if ($scope->skuList !== []) {
            $hasMatchingSku = $this->withoutAdDataScope(static function () use ($tenantId, $storeId, $scope): bool {
                $inCatalog = CatalogProduct::withoutGlobalScope(TenantScope::class)
                    ->where('tenant_id', $tenantId)
                    ->where('store_id', $storeId)
                    ->whereIn('sku', $scope->skuList)
                    ->exists();

                if ($inCatalog) {
                    return true;
                }

                return AdAccount::withoutGlobalScope(TenantScope::class)
                    ->where('tenant_id', $tenantId)
                    ->where('store_id', $storeId)
                    ->when($scope->adAccountIds !== [], static fn ($q) => $q->whereIn('id', $scope->adAccountIds))
                    ->whereIn('id', static function (QueryBuilder $sub) use ($tenantId, $scope): void {
                        $sub->select('ad_account_id')
                            ->from('ad_items')
                            ->where('tenant_id', $tenantId)
                            ->whereNull('deleted_at')
                            ->whereIn('sku', $scope->skuList);
                    })
                    ->exists();
            });

            if (! $hasMatchingSku) {
                return false;
            }
        }

        return true;
    }

    public function allowsAdAccount(User $user, AdAccount $adAccount): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $adAccount->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->resolveForUser($user, (int) $adAccount->tenant_id);

        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->platformIds !== [] && ! in_array((int) $adAccount->platform_id, $scope->platformIds, true)) {
            return false;
        }

        if ($scope->storeIds !== [] && ! in_array((int) $adAccount->store_id, $scope->storeIds, true)) {
            return false;
        }

        if ($scope->adAccountIds !== [] && ! in_array((int) $adAccount->id, $scope->adAccountIds, true)) {
            return false;
        }

        $tenantId = (int) $adAccount->tenant_id;
        $accountId = (int) $adAccount->id;

        if ($scope->campaignIds !== []) {
            $hasCampaign = $this->withoutAdDataScope(static fn (): bool => AdCampaign::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenantId)
                ->where('ad_account_id', $accountId)
                ->whereIn('id', $scope->campaignIds)
                ->exists());

            if (! $hasCampaign) {
                return false;
            }
        }

        if ($scope->skuList !== []) {
            $storeId = (int) $adAccount->store_id;
            $hasSku = $this->withoutAdDataScope(static function () use ($tenantId, $accountId, $storeId, $scope): bool {
                $hasAdItem = DB::table('ad_items')
                    ->where('tenant_id', $tenantId)
                    ->where('ad_account_id', $accountId)
                    ->whereNull('deleted_at')
                    ->whereIn('sku', $scope->skuList)
                    ->exists();

                if ($hasAdItem) {
                    return true;
                }

                return CatalogProduct::withoutGlobalScope(TenantScope::class)
                    ->where('tenant_id', $tenantId)
                    ->where('store_id', $storeId)
                    ->whereIn('sku', $scope->skuList)
                    ->exists();
            });

            if (! $hasSku) {
                return false;
            }
        }

        return true;
    }

    public function allowsAdAccountId(User $user, int $adAccountId): bool
    {
        $adAccount = $this->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::query()->find($adAccountId),
        );

        if (! $adAccount instanceof AdAccount) {
            return false;
        }

        return $this->allowsAdAccount($user, $adAccount);
    }

    public function allowsCatalogProduct(User $user, CatalogProduct $product): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $product->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->resolveForUser($user, (int) $product->tenant_id);

        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->skuList !== [] && ! in_array($product->sku, $scope->skuList, true)) {
            return false;
        }

        if ($scope->storeIds !== [] && ! in_array((int) $product->store_id, $scope->storeIds, true)) {
            return false;
        }

        if ($scope->platformIds !== []) {
            $storeMatchesPlatform = $this->withoutAdDataScope(static fn (): bool => Store::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $product->tenant_id)
                ->where('id', $product->store_id)
                ->whereIn('platform_id', $scope->platformIds)
                ->exists());

            if (! $storeMatchesPlatform) {
                return false;
            }
        }

        if ($scope->adAccountIds !== [] || $scope->campaignIds !== []) {
            $tenantId = (int) $product->tenant_id;
            $storeId = (int) $product->store_id;
            $accountMatchesStore = $this->withoutAdDataScope(static function () use ($tenantId, $storeId, $scope): bool {
                $query = AdAccount::withoutGlobalScope(TenantScope::class)
                    ->where('tenant_id', $tenantId)
                    ->where('store_id', $storeId);

                if ($scope->adAccountIds !== []) {
                    $query->whereIn('id', $scope->adAccountIds);
                }

                if ($scope->campaignIds !== []) {
                    $query->whereIn('id', static function (QueryBuilder $sub) use ($tenantId, $scope): void {
                        $sub->select('ad_account_id')
                            ->from('ad_campaigns')
                            ->where('tenant_id', $tenantId)
                            ->whereNull('deleted_at')
                            ->whereIn('id', $scope->campaignIds);
                    });
                }

                return $query->exists();
            });

            if (! $accountMatchesStore) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<int>|null
     */
    public function allowedAdAccountIds(User $user, ?int $tenantId = null): ?array
    {
        if ($user->is_platform_admin) {
            return null;
        }

        $effectiveTenantId = $tenantId
            ?? $this->tenantContext->tenantId()
            ?? ($user->tenant_id !== null ? (int) $user->tenant_id : null);

        if ($effectiveTenantId === null) {
            return [];
        }

        $scope = $this->resolveForUser($user, $effectiveTenantId);

        if ($scope->isAll()) {
            return null;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return [];
        }

        return $this->withoutAdDataScope(static function () use ($effectiveTenantId, $scope): array {
            $query = AdAccount::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $effectiveTenantId);

            if ($scope->platformIds !== []) {
                $query->whereIn('platform_id', $scope->platformIds);
            }

            if ($scope->storeIds !== []) {
                $query->whereIn('store_id', $scope->storeIds);
            }

            if ($scope->adAccountIds !== []) {
                $query->whereIn('id', $scope->adAccountIds);
            }

            if ($scope->campaignIds !== []) {
                $query->whereIn('id', static function (QueryBuilder $sub) use ($effectiveTenantId, $scope): void {
                    $sub->select('ad_account_id')
                        ->from('ad_campaigns')
                        ->where('tenant_id', $effectiveTenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('id', $scope->campaignIds);
                });
            }

            if ($scope->skuList !== []) {
                $query->where(static function ($sub) use ($effectiveTenantId, $scope): void {
                    $sub->whereIn('id', static function (QueryBuilder $itemSub) use ($effectiveTenantId, $scope): void {
                        $itemSub->select('ad_account_id')
                            ->from('ad_items')
                            ->where('tenant_id', $effectiveTenantId)
                            ->whereNull('deleted_at')
                            ->whereIn('sku', $scope->skuList);
                    })->orWhereIn('store_id', static function (QueryBuilder $prodSub) use ($effectiveTenantId, $scope): void {
                        $prodSub->select('store_id')
                            ->from('catalog_products')
                            ->where('tenant_id', $effectiveTenantId)
                            ->whereIn('sku', $scope->skuList);
                    });
                });
            }

            return $query->orderBy('id')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->values()
                ->all();
        });
    }

    /**
     * @return list<int>|null
     */
    public function allowedCampaignIds(User $user, ?int $tenantId = null): ?array
    {
        if ($user->is_platform_admin) {
            return null;
        }

        $effectiveTenantId = $tenantId
            ?? $this->tenantContext->tenantId()
            ?? ($user->tenant_id !== null ? (int) $user->tenant_id : null);

        if ($effectiveTenantId === null) {
            return [];
        }

        $scope = $this->resolveForUser($user, $effectiveTenantId);

        if ($scope->isAll()) {
            return null;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return [];
        }

        $allowedAccountIds = $this->allowedAdAccountIds($user, $effectiveTenantId);
        if ($allowedAccountIds === []) {
            return [];
        }

        return $this->withoutAdDataScope(static function () use ($effectiveTenantId, $scope, $allowedAccountIds): array {
            $query = AdCampaign::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $effectiveTenantId);

            if ($allowedAccountIds !== null) {
                $query->whereIn('ad_account_id', $allowedAccountIds);
            }

            if ($scope->platformIds !== []) {
                $query->whereIn('platform_id', $scope->platformIds);
            }

            if ($scope->campaignIds !== []) {
                $query->whereIn('id', $scope->campaignIds);
            }

            if ($scope->skuList !== []) {
                $query->whereIn('id', static function (QueryBuilder $sub) use ($effectiveTenantId, $scope): void {
                    $sub->select('campaign_id')
                        ->from('ad_items')
                        ->where('tenant_id', $effectiveTenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            }

            return $query->orderBy('id')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->values()
                ->all();
        });
    }

    private function isCompletelyEmptyScope(ResolvedDataScope $scope): bool
    {
        return $scope->platformIds === []
            && $scope->storeIds === []
            && $scope->adAccountIds === []
            && $scope->skuList === []
            && $scope->campaignIds === [];
    }

    /**
     * @return list<int>
     */
    private function resolveUserRoleIdsInTenant(User $user, int $tenantId): array
    {
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');

        $pivotTable = $tableNames['model_has_roles'] ?? 'model_has_roles';
        $rolePivotKey = $columnNames['role_pivot_key'] ?? 'role_id';
        $morphKey = $columnNames['model_morph_key'] ?? 'model_id';
        $teamKey = $columnNames['team_foreign_key'] ?? 'tenant_id';

        return DB::table($pivotTable)
            ->where('model_type', $user->getMorphClass())
            ->where($morphKey, $user->id)
            ->where($teamKey, $tenantId)
            ->pluck($rolePivotKey)
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    private function hasTenantAdminRole(User $user, int $tenantId): bool
    {
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');

        $rolesTable = $tableNames['roles'] ?? 'roles';
        $pivotTable = $tableNames['model_has_roles'] ?? 'model_has_roles';
        $rolePivotKey = $columnNames['role_pivot_key'] ?? 'role_id';
        $morphKey = $columnNames['model_morph_key'] ?? 'model_id';
        $teamKey = $columnNames['team_foreign_key'] ?? 'tenant_id';

        return DB::table($pivotTable)
            ->join($rolesTable, "{$rolesTable}.id", '=', "{$pivotTable}.{$rolePivotKey}")
            ->where("{$pivotTable}.model_type", $user->getMorphClass())
            ->where("{$pivotTable}.{$morphKey}", $user->id)
            ->where("{$pivotTable}.{$teamKey}", $tenantId)
            ->where("{$rolesTable}.name", 'tenant_admin')
            ->exists();
    }

    private function fromScopeModel(DataPermissionScope $scope, string $source): ResolvedDataScope
    {
        if ($scope->scope_mode === 'all') {
            return new ResolvedDataScope(
                mode: 'all',
                source: $source,
            );
        }

        return new ResolvedDataScope(
            mode: 'custom',
            source: $source,
            platformIds: $this->normalizeIntList($scope->platform_ids),
            storeIds: $this->normalizeIntList($scope->store_ids),
            adAccountIds: $this->normalizeIntList($scope->ad_account_ids),
            skuList: $this->normalizeStringList($scope->sku_list),
            campaignIds: $this->normalizeIntList($scope->campaign_ids),
        );
    }

    /**
     * @param  Collection<int, DataPermissionScope>  $scopes
     */
    private function mergeCustomScopes(Collection $scopes, string $source): ResolvedDataScope
    {
        $platformIds = [];
        $storeIds = [];
        $adAccountIds = [];
        $skuList = [];
        $campaignIds = [];

        foreach ($scopes as $scope) {
            $platformIds = [...$platformIds, ...$this->normalizeIntList($scope->platform_ids)];
            $storeIds = [...$storeIds, ...$this->normalizeIntList($scope->store_ids)];
            $adAccountIds = [...$adAccountIds, ...$this->normalizeIntList($scope->ad_account_ids)];
            $skuList = [...$skuList, ...$this->normalizeStringList($scope->sku_list)];
            $campaignIds = [...$campaignIds, ...$this->normalizeIntList($scope->campaign_ids)];
        }

        return new ResolvedDataScope(
            mode: 'custom',
            source: $source,
            platformIds: $this->uniqueSortedInts($platformIds),
            storeIds: $this->uniqueSortedInts($storeIds),
            adAccountIds: $this->uniqueSortedInts($adAccountIds),
            skuList: $this->uniqueSortedStrings($skuList),
            campaignIds: $this->uniqueSortedInts($campaignIds),
        );
    }

    /**
     * @return list<int>
     */
    private function normalizeIntList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return $this->uniqueSortedInts(array_map(
            static fn (mixed $value): int => (int) $value,
            array_filter($values, static fn (mixed $value): bool => is_numeric($value) && (int) $value > 0),
        ));
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return $this->uniqueSortedStrings(array_map(
            static fn (mixed $value): string => trim((string) $value),
            array_filter($values, static fn (mixed $value): bool => is_string($value) && trim($value) !== ''),
        ));
    }

    /**
     * @param  array<int, int>  $values
     * @return list<int>
     */
    private function uniqueSortedInts(array $values): array
    {
        $unique = array_values(array_unique($values));
        sort($unique);

        return $unique;
    }

    /**
     * @param  array<int, string>  $values
     * @return list<string>
     */
    private function uniqueSortedStrings(array $values): array
    {
        $unique = array_values(array_unique($values));
        sort($unique);

        return $unique;
    }
}
