<?php

declare(strict_types=1);

namespace App\Domain\Ads;

use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\ResolvedDataScope;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\CatalogProduct;
use App\Models\Scopes\TenantScope;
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

        return $this->allowsAccountDimensions($scope, (int) $negativeKeyword->ad_account_id, false);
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

    private function isCompletelyEmptyScope(ResolvedDataScope $scope): bool
    {
        return $scope->platformIds === []
            && $scope->storeIds === []
            && $scope->adAccountIds === []
            && $scope->skuList === []
            && $scope->campaignIds === [];
    }
}
