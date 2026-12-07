<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\ResolvedDataScope;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdDailyMetric;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdPlacementDailyMetric;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AnalyticsScopeService
{
    private const string DEFAULT_MAX_DATE = '2026-12-06';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
    ) {}

    public function resolve(
        User $user,
        AnalyticsFilterCriteria $filters,
        string $sourceTable = 'ad_daily_metrics',
    ): AnalyticsScopeContext {
        $tenantId = $this->tenantContext->tenantId() ?? ($user->tenant_id !== null ? (int) $user->tenant_id : null);
        $dataScope = $this->dataScopeResolver->resolveForUser($user, $tenantId);

        $accountQuery = AdAccount::query()->with(['platform', 'store', 'owner']);
        $this->applyAccountFilters($accountQuery, $filters);

        /** @var Collection<int, AdAccount> $accounts */
        $accounts = $accountQuery->orderBy('id')->get()->keyBy('id');

        $skuRestricted = $dataScope->isCustom() && $dataScope->skuList !== [];
        $campaignRestricted = ($dataScope->isCustom() && ($dataScope->campaignIds !== [] || $skuRestricted))
            || $filters->hasCampaignFilter();

        if ($accounts->isEmpty()) {
            return $this->buildEmptyContext(
                tenantId: $tenantId,
                dataScope: $dataScope,
                filters: $filters,
                sourceTable: $sourceTable,
                campaignRestricted: $campaignRestricted,
                skuRestricted: $skuRestricted,
            );
        }

        /** @var list<int> $candidateAccountIds */
        $candidateAccountIds = $accounts->keys()->map(static fn (int|string $id): int => (int) $id)->values()->all();

        /** @var Collection<int, AdCampaign> $campaigns */
        $campaigns = collect();
        /** @var list<int> $campaignIds */
        $campaignIds = [];
        /** @var Collection<int, AdGroup> $adGroups */
        $adGroups = collect();
        /** @var list<int> $adGroupIds */
        $adGroupIds = [];
        /** @var list<int> $itemIds */
        $itemIds = [];

        if ($skuRestricted) {
            $itemQuery = AdItem::query()
                ->whereIn('ad_account_id', $candidateAccountIds)
                ->whereIn('sku', $dataScope->skuList);

            if ($dataScope->campaignIds !== []) {
                $itemQuery->whereIn('campaign_id', $dataScope->campaignIds);
            }
            if ($filters->campaignId !== null) {
                $itemQuery->where('campaign_id', $filters->campaignId);
            }
            if ($filters->adGroupId !== null) {
                $itemQuery->where('ad_group_id', $filters->adGroupId);
            }
            if (($filters->campaignType !== null && $filters->campaignType !== '') || ($filters->targetingType !== null && $filters->targetingType !== '')) {
                $itemQuery->whereHas('campaign', static function (Builder $sub) use ($filters): void {
                    if ($filters->campaignType !== null && $filters->campaignType !== '') {
                        $sub->where('campaign_type', $filters->campaignType);
                    }
                    if ($filters->targetingType !== null && $filters->targetingType !== '') {
                        $sub->where('targeting_type', $filters->targetingType);
                    }
                });
            }

            /** @var Collection<int, AdItem> $items */
            $items = $itemQuery->orderBy('id')->get();
            if ($items->isEmpty()) {
                return $this->buildEmptyContext(
                    tenantId: $tenantId,
                    dataScope: $dataScope,
                    filters: $filters,
                    sourceTable: $sourceTable,
                    campaignRestricted: true,
                    skuRestricted: true,
                );
            }

            $itemCampaignIds = $items
                ->pluck('campaign_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $campaignQuery = AdCampaign::query()
                ->with(['platform', 'adAccount.store', 'adAccount.owner'])
                ->whereIn('ad_account_id', $candidateAccountIds)
                ->whereIn('id', $itemCampaignIds);

            if ($filters->campaignId !== null) {
                $campaignQuery->where('id', $filters->campaignId);
            }
            if ($filters->campaignType !== null && $filters->campaignType !== '') {
                $campaignQuery->where('campaign_type', $filters->campaignType);
            }
            if ($filters->targetingType !== null && $filters->targetingType !== '') {
                $campaignQuery->where('targeting_type', $filters->targetingType);
            }

            $campaigns = $campaignQuery->orderBy('id')->get()->keyBy('id');

            if ($campaigns->isEmpty()) {
                return $this->buildEmptyContext(
                    tenantId: $tenantId,
                    dataScope: $dataScope,
                    filters: $filters,
                    sourceTable: $sourceTable,
                    campaignRestricted: true,
                    skuRestricted: true,
                );
            }

            $campaignIds = $campaigns->keys()->map(static fn (int|string $id): int => (int) $id)->values()->all();
            $itemIds = $items
                ->filter(static fn (AdItem $item): bool => in_array((int) $item->campaign_id, $campaignIds, true))
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->values()
                ->all();

            if ($itemIds === []) {
                return $this->buildEmptyContext(
                    tenantId: $tenantId,
                    dataScope: $dataScope,
                    filters: $filters,
                    sourceTable: $sourceTable,
                    campaignRestricted: true,
                    skuRestricted: true,
                );
            }

            if ($filters->adGroupId !== null) {
                $adGroups = AdGroup::query()
                    ->with(['campaign', 'adAccount.store'])
                    ->whereIn('campaign_id', $campaignIds)
                    ->where('id', $filters->adGroupId)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('id');

                if ($adGroups->isEmpty()) {
                    return $this->buildEmptyContext(
                        tenantId: $tenantId,
                        dataScope: $dataScope,
                        filters: $filters,
                        sourceTable: $sourceTable,
                        campaignRestricted: true,
                        skuRestricted: true,
                    );
                }

                $adGroupIds = $adGroups->keys()->map(static fn (int|string $id): int => (int) $id)->values()->all();
            }

            $allowedAccountIdsFromCampaigns = $campaigns
                ->pluck('ad_account_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $accounts = $accounts->only($allowedAccountIdsFromCampaigns)->keyBy('id');
        } elseif ($campaignRestricted) {
            $campaignQuery = AdCampaign::query()
                ->with(['platform', 'adAccount.store', 'adAccount.owner'])
                ->whereIn('ad_account_id', $candidateAccountIds);

            if ($dataScope->isCustom() && $dataScope->campaignIds !== []) {
                $campaignQuery->whereIn('id', $dataScope->campaignIds);
            }
            if ($filters->campaignId !== null) {
                $campaignQuery->where('id', $filters->campaignId);
            }
            if ($filters->campaignType !== null && $filters->campaignType !== '') {
                $campaignQuery->where('campaign_type', $filters->campaignType);
            }
            if ($filters->targetingType !== null && $filters->targetingType !== '') {
                $campaignQuery->where('targeting_type', $filters->targetingType);
            }
            if ($filters->adGroupId !== null) {
                $adGroupId = $filters->adGroupId;
                $campaignQuery->whereHas('adGroups', static function (Builder $sub) use ($adGroupId): void {
                    $sub->where('id', $adGroupId);
                });
            }

            $campaigns = $campaignQuery->orderBy('id')->get()->keyBy('id');

            if ($campaigns->isEmpty()) {
                return $this->buildEmptyContext(
                    tenantId: $tenantId,
                    dataScope: $dataScope,
                    filters: $filters,
                    sourceTable: $sourceTable,
                    campaignRestricted: true,
                    skuRestricted: false,
                );
            }

            $campaignIds = $campaigns->keys()->map(static fn (int|string $id): int => (int) $id)->values()->all();

            if ($filters->adGroupId !== null) {
                $adGroups = AdGroup::query()
                    ->with(['campaign', 'adAccount.store'])
                    ->whereIn('campaign_id', $campaignIds)
                    ->where('id', $filters->adGroupId)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('id');

                if ($adGroups->isEmpty()) {
                    return $this->buildEmptyContext(
                        tenantId: $tenantId,
                        dataScope: $dataScope,
                        filters: $filters,
                        sourceTable: $sourceTable,
                        campaignRestricted: true,
                        skuRestricted: false,
                    );
                }

                $adGroupIds = $adGroups->keys()->map(static fn (int|string $id): int => (int) $id)->values()->all();
            }

            $allowedAccountIdsFromCampaigns = $campaigns
                ->pluck('ad_account_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $accounts = $accounts->only($allowedAccountIdsFromCampaigns)->keyBy('id');
        }

        /** @var list<int> $accountIds */
        $accountIds = $accounts->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();

        /** @var list<int> $storeIds */
        $storeIds = $accounts
            ->pluck('store_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($accountIds === []) {
            return $this->buildEmptyContext(
                tenantId: $tenantId,
                dataScope: $dataScope,
                filters: $filters,
                sourceTable: $sourceTable,
                campaignRestricted: $campaignRestricted,
                skuRestricted: $skuRestricted,
            );
        }

        if ($skuRestricted) {
            $metricEntityType = 'item';
            $metricEntityIds = $itemIds;
        } elseif ($filters->adGroupId !== null) {
            $metricEntityType = 'ad_group';
            $metricEntityIds = $adGroupIds;
        } elseif ($campaignRestricted) {
            $metricEntityType = 'campaign';
            $metricEntityIds = $campaignIds;
        } else {
            $metricEntityType = 'account';
            $metricEntityIds = $accountIds;
        }

        [$fromDate, $toDate, $prevFromDate, $prevToDate, $days] = $this->resolvePeriod(
            filters: $filters,
            sourceTable: $sourceTable,
            accountIds: $accountIds,
            campaignRestricted: $campaignRestricted,
            campaignIds: $campaignIds,
            metricEntityType: $metricEntityType,
            metricEntityIds: $metricEntityIds,
        );

        return new AnalyticsScopeContext(
            hasAccess: true,
            tenantId: $tenantId,
            currency: strtoupper(trim($filters->displayCurrency)),
            attributionWindow: $filters->attributionWindow,
            fromDate: $fromDate,
            toDate: $toDate,
            previousFromDate: $prevFromDate,
            previousToDate: $prevToDate,
            days: $days,
            dataScope: $dataScope,
            filters: $filters,
            accounts: $accounts,
            accountIds: $accountIds,
            storeIds: $storeIds,
            campaignRestricted: $campaignRestricted,
            campaigns: $campaigns,
            campaignIds: $campaignIds,
            adGroups: $adGroups,
            adGroupIds: $adGroupIds,
            metricEntityType: $metricEntityType,
            metricEntityIds: $metricEntityIds,
            skuRestricted: $skuRestricted,
            itemIds: $itemIds,
        );
    }

    /**
     * @param  Builder<AdAccount>  $query
     */
    private function applyAccountFilters(Builder $query, AnalyticsFilterCriteria $filters): void
    {
        if ($filters->platformId !== null) {
            $query->where('platform_id', $filters->platformId);
        }

        if ($filters->marketplace !== null && $filters->marketplace !== '') {
            $query->where('marketplace', strtoupper(trim($filters->marketplace)));
        }

        if ($filters->storeId !== null) {
            $query->where('store_id', $filters->storeId);
        }

        if ($filters->adAccountId !== null) {
            $query->where('id', $filters->adAccountId);
        }

        if ($filters->accountType !== null && $filters->accountType !== '') {
            $query->where('account_type', $filters->accountType);
        }

        if ($filters->brand !== null && $filters->brand !== '') {
            if ($filters->brand === '__unassigned__') {
                $query->where(static function (Builder $sub): void {
                    $sub->whereNull('brand')->orWhere('brand', '');
                });
            } else {
                $query->where('brand', 'like', '%'.trim($filters->brand).'%');
            }
        }

        if ($filters->productLine !== null && $filters->productLine !== '') {
            if ($filters->productLine === '__unassigned__') {
                $query->where(static function (Builder $sub): void {
                    $sub->whereNull('product_line')->orWhere('product_line', '');
                });
            } else {
                $query->where('product_line', 'like', '%'.trim($filters->productLine).'%');
            }
        }

        if ($filters->ownerUserId !== null) {
            $query->where('owner_user_id', $filters->ownerUserId);
        }
    }

    private function buildEmptyContext(
        ?int $tenantId,
        ResolvedDataScope $dataScope,
        AnalyticsFilterCriteria $filters,
        string $sourceTable,
        bool $campaignRestricted,
        bool $skuRestricted = false,
    ): AnalyticsScopeContext {
        [$fromDate, $toDate, $prevFromDate, $prevToDate, $days] = $this->resolvePeriod(
            filters: $filters,
            sourceTable: $sourceTable,
            accountIds: [],
            campaignRestricted: $campaignRestricted,
            campaignIds: [],
            metricEntityType: 'account',
            metricEntityIds: [],
        );

        return new AnalyticsScopeContext(
            hasAccess: false,
            tenantId: $tenantId,
            currency: strtoupper(trim($filters->displayCurrency)),
            attributionWindow: $filters->attributionWindow,
            fromDate: $fromDate,
            toDate: $toDate,
            previousFromDate: $prevFromDate,
            previousToDate: $prevToDate,
            days: $days,
            dataScope: $dataScope,
            filters: $filters,
            accounts: collect(),
            accountIds: [],
            storeIds: [],
            campaignRestricted: $campaignRestricted,
            campaigns: collect(),
            campaignIds: [],
            adGroups: collect(),
            adGroupIds: [],
            metricEntityType: 'account',
            metricEntityIds: [],
            skuRestricted: $skuRestricted,
            itemIds: [],
        );
    }

    /**
     * @param  list<int>  $accountIds
     * @param  list<int>  $campaignIds
     * @param  list<int>  $metricEntityIds
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable, 3: CarbonImmutable, 4: int}
     */
    private function resolvePeriod(
        AnalyticsFilterCriteria $filters,
        string $sourceTable,
        array $accountIds,
        bool $campaignRestricted,
        array $campaignIds,
        string $metricEntityType,
        array $metricEntityIds,
    ): array {
        $from = $filters->dateFrom !== null && trim($filters->dateFrom) !== ''
            ? CarbonImmutable::parse(trim($filters->dateFrom), 'UTC')->startOfDay()
            : null;

        $to = $filters->dateTo !== null && trim($filters->dateTo) !== ''
            ? CarbonImmutable::parse(trim($filters->dateTo), 'UTC')->startOfDay()
            : null;

        if ($from !== null && $to !== null) {
            $resolvedFrom = $from->lte($to) ? $from : $to;
            $resolvedTo = $from->lte($to) ? $to : $from;
        } elseif ($to !== null) {
            $resolvedTo = $to;
            $resolvedFrom = $resolvedTo->subDays(29);
        } else {
            $maxDate = $this->resolveMaxAvailableDate(
                sourceTable: $sourceTable,
                accountIds: $accountIds,
                campaignRestricted: $campaignRestricted,
                campaignIds: $campaignIds,
                metricEntityType: $metricEntityType,
                metricEntityIds: $metricEntityIds,
            );

            if ($from !== null) {
                $resolvedFrom = $from;
                $resolvedTo = $maxDate->gte($from) ? $maxDate : $from;
            } else {
                $resolvedTo = $maxDate;
                $resolvedFrom = $resolvedTo->subDays(29);
            }
        }

        $days = (int) $resolvedFrom->diffInDays($resolvedTo) + 1;
        $prevTo = $resolvedFrom->subDay();
        $prevFrom = $prevTo->subDays($days - 1);

        return [$resolvedFrom, $resolvedTo, $prevFrom, $prevTo, $days];
    }

    /**
     * @param  list<int>  $accountIds
     * @param  list<int>  $campaignIds
     * @param  list<int>  $metricEntityIds
     */
    private function resolveMaxAvailableDate(
        string $sourceTable,
        array $accountIds,
        bool $campaignRestricted,
        array $campaignIds,
        string $metricEntityType,
        array $metricEntityIds,
    ): CarbonImmutable {
        $maxDate = null;

        if ($sourceTable === 'ad_placement_daily_metrics') {
            $query = AdPlacementDailyMetric::query();
            if ($accountIds !== []) {
                $query->whereIn('account_id', $accountIds);
            }
            if ($campaignRestricted && $campaignIds !== []) {
                $query->whereIn('campaign_id', $campaignIds);
            }
            $maxDate = $query->max('metric_date');
        }

        if ($maxDate === null) {
            $query = AdDailyMetric::query();
            if ($accountIds !== []) {
                $query->whereIn('account_id', $accountIds);
            }
            if ($metricEntityIds !== []) {
                $query->where('entity_type', $metricEntityType)
                    ->whereIn('entity_id', $metricEntityIds);
            }
            $maxDate = $query->max('metric_date');
        }

        if ($maxDate === null) {
            $maxDate = AdDailyMetric::query()->max('metric_date');
        }

        if ($maxDate !== null && trim((string) $maxDate) !== '') {
            return CarbonImmutable::parse((string) $maxDate, 'UTC')->startOfDay();
        }

        return CarbonImmutable::parse(self::DEFAULT_MAX_DATE, 'UTC')->startOfDay();
    }
}
