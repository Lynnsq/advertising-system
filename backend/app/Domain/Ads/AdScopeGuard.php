<?php

declare(strict_types=1);

namespace App\Domain\Ads;

use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\ResolvedDataScope;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AdPlatform;
use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\CatalogProduct;
use App\Models\DaypartingSchedule;
use App\Models\DssLineItem;
use App\Models\ReconciliationLog;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\User;

class AdScopeGuard
{
    public function __construct(
        private readonly DataScopeResolver $dataScopeResolver,
    ) {}

    public function allowsAdAccount(User $user, AdAccount $adAccount): bool
    {
        return $this->dataScopeResolver->allowsAdAccount($user, $adAccount);
    }

    public function allowsCatalogProduct(User $user, CatalogProduct $product): bool
    {
        return $this->dataScopeResolver->allowsCatalogProduct($user, $product);
    }

    public function allowsCampaign(User $user, AdCampaign $campaign): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $campaign->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $campaign->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->platformIds !== [] && ! in_array((int) $campaign->platform_id, $scope->platformIds, true)) {
            return false;
        }

        if ($scope->campaignIds !== [] && ! in_array((int) $campaign->id, $scope->campaignIds, true)) {
            return false;
        }

        if ($scope->skuList !== [] && ! $this->campaignMatchesSkuList((int) $campaign->tenant_id, (int) $campaign->id, $scope->skuList)) {
            return false;
        }

        return $this->allowsAccountDimensions($scope, (int) $campaign->ad_account_id, true);
    }

    public function allowsAdGroup(User $user, AdGroup $adGroup): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $adGroup->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $adGroup->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->campaignIds !== [] && ! in_array((int) $adGroup->campaign_id, $scope->campaignIds, true)) {
            return false;
        }

        if ($scope->skuList !== [] && ! $this->adGroupMatchesSkuList((int) $adGroup->tenant_id, (int) $adGroup->id, $scope->skuList)) {
            return false;
        }

        return $this->allowsAccountDimensions($scope, (int) $adGroup->ad_account_id, false);
    }

    public function allowsAdItem(User $user, AdItem $item): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $item->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $item->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->campaignIds !== [] && ! in_array((int) $item->campaign_id, $scope->campaignIds, true)) {
            return false;
        }

        if ($scope->skuList !== [] && ! in_array($item->sku, $scope->skuList, true)) {
            return false;
        }

        return $this->allowsAccountDimensions($scope, (int) $item->ad_account_id, false);
    }

    public function allowsAdKeyword(User $user, AdKeyword $keyword): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $keyword->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $keyword->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->campaignIds !== [] && ! in_array((int) $keyword->campaign_id, $scope->campaignIds, true)) {
            return false;
        }

        if ($scope->skuList !== [] && ! $this->adGroupMatchesSkuList((int) $keyword->tenant_id, (int) $keyword->ad_group_id, $scope->skuList)) {
            return false;
        }

        return $this->allowsAccountDimensions($scope, (int) $keyword->ad_account_id, false);
    }

    public function allowsAdNegativeKeyword(User $user, AdNegativeKeyword $negativeKeyword): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $negativeKeyword->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $negativeKeyword->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->campaignIds !== [] && ! in_array((int) $negativeKeyword->campaign_id, $scope->campaignIds, true)) {
            return false;
        }

        if ($scope->skuList !== [] && ! $this->campaignMatchesSkuList((int) $negativeKeyword->tenant_id, (int) $negativeKeyword->campaign_id, $scope->skuList)) {
            return false;
        }

        return $this->allowsAccountDimensions($scope, (int) $negativeKeyword->ad_account_id, false);
    }

    public function allowsDaypartingSchedule(User $user, DaypartingSchedule $schedule): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $schedule->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $schedule->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->campaignIds !== [] && ! in_array((int) $schedule->campaign_id, $scope->campaignIds, true)) {
            return false;
        }

        if ($scope->skuList !== [] && ! $this->campaignMatchesSkuList((int) $schedule->tenant_id, (int) $schedule->campaign_id, $scope->skuList)) {
            return false;
        }

        return $this->allowsAccountDimensions($scope, (int) $schedule->ad_account_id, false);
    }

    public function allowsDssLineItem(User $user, DssLineItem $lineItem): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $lineItem->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $lineItem->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($scope->campaignIds !== [] && ! in_array((int) $lineItem->campaign_id, $scope->campaignIds, true)) {
            return false;
        }

        if ($scope->skuList !== [] && ! $this->campaignMatchesSkuList((int) $lineItem->tenant_id, (int) $lineItem->campaign_id, $scope->skuList)) {
            return false;
        }

        return $this->allowsAccountDimensions($scope, (int) $lineItem->ad_account_id, false);
    }

    public function allowsReconciliationLog(User $user, ReconciliationLog $log): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $log->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        return $this->allowsAccountIdForTenant($user, (int) $log->tenant_id, (int) $log->ad_account_id);
    }

    public function allowsAlertRule(User $user, AlertRule $rule): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $rule->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $rule->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($rule->ad_account_id === null) {
            return false;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        return $this->allowsAccountIdForTenant($user, (int) $rule->tenant_id, (int) $rule->ad_account_id);
    }

    public function allowsAlertLog(User $user, AlertLog $log): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $log->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $log->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($log->ad_account_id === null) {
            return false;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        return $this->allowsAccountIdForTenant($user, (int) $log->tenant_id, (int) $log->ad_account_id);
    }

    public function allowsAdCreative(User $user, AdCreative $creative): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ((int) $creative->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        $scope = $this->dataScopeResolver->resolveForUser($user, (int) $creative->tenant_id);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        if ($creative->campaign_id !== null && $scope->campaignIds !== [] && ! in_array((int) $creative->campaign_id, $scope->campaignIds, true)) {
            return false;
        }

        return $this->allowsAccountIdForTenant($user, (int) $creative->tenant_id, (int) $creative->ad_account_id);
    }

    /**
     * @param  array<string, mixed>  $scopeFilter
     */
    public function allowsAutomationScopeFilter(User $user, array $scopeFilter): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if ($user->tenant_id === null) {
            return false;
        }

        $tenantId = (int) $user->tenant_id;
        $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
        if ($scope->isAll()) {
            return true;
        }

        if ($this->isCompletelyEmptyScope($scope)) {
            return false;
        }

        foreach (['ad_account_ids', 'store_ids', 'campaign_ids', 'platform_ids'] as $key) {
            if ($this->hasInvalidNonEmptyIdFilter($scopeFilter[$key] ?? null)) {
                return false;
            }
        }

        $adAccountIds = $this->normalizePositiveIntList($scopeFilter['ad_account_ids'] ?? null);
        $storeIds = $this->normalizePositiveIntList($scopeFilter['store_ids'] ?? null);
        $campaignIds = $this->normalizePositiveIntList($scopeFilter['campaign_ids'] ?? null);
        $platformIds = $this->normalizePositiveIntList($scopeFilter['platform_ids'] ?? null);

        if ($adAccountIds === [] && $storeIds === [] && $campaignIds === [] && $platformIds === []) {
            return false;
        }

        if ($campaignIds !== []) {
            /** @var array<int, AdCampaign> $campaigns */
            $campaigns = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdCampaign::withoutGlobalScope(TenantScope::class)
                    ->whereIn('id', $campaignIds)
                    ->get()
                    ->keyBy('id')
                    ->all(),
            );

            foreach ($campaignIds as $campaignId) {
                $campaign = $campaigns[$campaignId] ?? null;
                if (! $campaign instanceof AdCampaign || (int) $campaign->tenant_id !== $tenantId) {
                    return false;
                }
                if (! $this->allowsCampaign($user, $campaign)) {
                    return false;
                }
            }
        }

        if ($adAccountIds !== []) {
            if ($scope->campaignIds !== [] && $campaignIds === []) {
                return false;
            }

            /** @var array<int, AdAccount> $accounts */
            $accounts = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdAccount::withoutGlobalScope(TenantScope::class)
                    ->whereIn('id', $adAccountIds)
                    ->get()
                    ->keyBy('id')
                    ->all(),
            );

            foreach ($adAccountIds as $adAccountId) {
                $account = $accounts[$adAccountId] ?? null;
                if (! $account instanceof AdAccount || (int) $account->tenant_id !== $tenantId) {
                    return false;
                }
                if (! $this->dataScopeResolver->allowsAdAccount($user, $account)) {
                    return false;
                }
            }
        }

        if ($storeIds !== []) {
            if ($adAccountIds === [] && $campaignIds === [] && $scope->campaignIds !== []) {
                return false;
            }

            /** @var array<int, Store> $stores */
            $stores = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => Store::withoutGlobalScope(TenantScope::class)
                    ->whereIn('id', $storeIds)
                    ->get()
                    ->keyBy('id')
                    ->all(),
            );

            foreach ($storeIds as $storeId) {
                $store = $stores[$storeId] ?? null;
                if (! $store instanceof Store || (int) $store->tenant_id !== $tenantId) {
                    return false;
                }
                if (! $this->dataScopeResolver->allowsStore($user, $store)) {
                    return false;
                }
            }

            if ($adAccountIds === [] && $campaignIds === [] && $scope->adAccountIds !== []) {
                $hasDisallowedAccountInStore = $this->dataScopeResolver->withoutAdDataScope(
                    static fn (): bool => AdAccount::withoutGlobalScope(TenantScope::class)
                        ->where('tenant_id', $tenantId)
                        ->whereIn('store_id', $storeIds)
                        ->whereNotIn('id', $scope->adAccountIds)
                        ->exists(),
                );

                if ($hasDisallowedAccountInStore) {
                    return false;
                }
            }
        }

        if ($platformIds !== []) {
            $existingPlatformCount = AdPlatform::query()
                ->whereIn('id', $platformIds)
                ->count();

            if ($existingPlatformCount !== count($platformIds)) {
                return false;
            }

            if ($scope->platformIds !== []) {
                foreach ($platformIds as $platformId) {
                    if (! in_array($platformId, $scope->platformIds, true)) {
                        return false;
                    }
                }
            }

            if ($storeIds === [] && $adAccountIds === [] && $campaignIds === []) {
                if ($scope->campaignIds !== []) {
                    return false;
                }

                if ($scope->storeIds !== [] || $scope->adAccountIds !== []) {
                    $allowedAccountIds = $this->dataScopeResolver->allowedAdAccountIds($user, $tenantId) ?? [];

                    if ($allowedAccountIds === []) {
                        return false;
                    }

                    $hasDisallowedAccountOnPlatform = $this->dataScopeResolver->withoutAdDataScope(
                        static fn (): bool => AdAccount::withoutGlobalScope(TenantScope::class)
                            ->where('tenant_id', $tenantId)
                            ->whereIn('platform_id', $platformIds)
                            ->whereNotIn('id', $allowedAccountIds)
                            ->exists(),
                    );

                    if ($hasDisallowedAccountOnPlatform) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function allowsAccountDimensions(
        ResolvedDataScope $scope,
        int $adAccountId,
        bool $modelHasPlatformColumn,
    ): bool {
        if ($scope->adAccountIds !== [] && ! in_array($adAccountId, $scope->adAccountIds, true)) {
            return false;
        }

        $needsAccountLookup = $scope->storeIds !== [] || (! $modelHasPlatformColumn && $scope->platformIds !== []);
        if (! $needsAccountLookup) {
            return true;
        }

        $adAccount = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::withoutGlobalScope(TenantScope::class)
                ->select(['id', 'platform_id', 'store_id'])
                ->find($adAccountId),
        );

        if (! $adAccount instanceof AdAccount) {
            return false;
        }

        if ($scope->storeIds !== [] && ! in_array((int) $adAccount->store_id, $scope->storeIds, true)) {
            return false;
        }

        if (! $modelHasPlatformColumn && $scope->platformIds !== [] && ! in_array((int) $adAccount->platform_id, $scope->platformIds, true)) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $skuList
     */
    private function campaignMatchesSkuList(int $tenantId, int $campaignId, array $skuList): bool
    {
        return $this->dataScopeResolver->withoutAdDataScope(
            static fn (): bool => AdItem::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenantId)
                ->where('campaign_id', $campaignId)
                ->whereIn('sku', $skuList)
                ->exists(),
        );
    }

    /**
     * @param  list<string>  $skuList
     */
    private function adGroupMatchesSkuList(int $tenantId, int $adGroupId, array $skuList): bool
    {
        return $this->dataScopeResolver->withoutAdDataScope(
            static fn (): bool => AdItem::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenantId)
                ->where('ad_group_id', $adGroupId)
                ->whereIn('sku', $skuList)
                ->exists(),
        );
    }

    private function allowsAccountIdForTenant(User $user, int $tenantId, int $adAccountId): bool
    {
        $adAccount = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::withoutGlobalScope(TenantScope::class)
                ->find($adAccountId),
        );

        if (! $adAccount instanceof AdAccount || (int) $adAccount->tenant_id !== $tenantId) {
            return false;
        }

        return $this->dataScopeResolver->allowsAdAccount($user, $adAccount);
    }

    private function isCompletelyEmptyScope(ResolvedDataScope $scope): bool
    {
        return $scope->platformIds === []
            && $scope->storeIds === []
            && $scope->adAccountIds === []
            && $scope->skuList === []
            && $scope->campaignIds === [];
    }

    private function hasInvalidNonEmptyIdFilter(mixed $raw): bool
    {
        if ($raw === null || $raw === [] || $raw === '') {
            return false;
        }

        if (! is_array($raw)) {
            return ! (is_numeric($raw) && (int) $raw > 0);
        }

        foreach ($raw as $item) {
            if (! is_numeric($item) || (int) $item <= 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private function normalizePositiveIntList(mixed $raw): array
    {
        if (is_numeric($raw) && (int) $raw > 0) {
            return [(int) $raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $ids = array_values(array_unique(array_map(
            static fn (mixed $value): int => (int) $value,
            array_filter($raw, static fn (mixed $value): bool => is_numeric($value) && (int) $value > 0),
        )));
        sort($ids);

        return $ids;
    }
}
