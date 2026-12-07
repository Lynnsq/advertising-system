<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Models\AdDailyMetric;
use App\Models\AdEventAnnotation;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\DssLineItem;
use App\Models\StoreDailySale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class DashboardAnalyticsService
{
    /**
     * @var list<string>
     */
    private const array CHANGE_METRICS = [
        'spend',
        'sales',
        'advertised_sales',
        'other_sales',
        'roas',
        'acos',
        'tacos',
        'ctr',
        'cpc',
        'cpm',
        'cvr',
        'impressions',
        'clicks',
        'orders',
        'units',
    ];

    public function __construct(
        private readonly AnalyticsScopeService $scopeService,
        private readonly AnalyticsMetricsService $metricsService,
        private readonly AnalyticsCurrencyService $currencyService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function kpi(User $user, AnalyticsFilterCriteria $filters): array
    {
        $scope = $this->scopeService->resolve($user, $filters);

        $current = $this->metricsService->aggregatePeriod($scope, $scope->fromDate, $scope->toDate);
        $previous = $this->metricsService->aggregatePeriod($scope, $scope->previousFromDate, $scope->previousToDate);
        $changes = $this->metricsService->computeChanges($current, $previous, self::CHANGE_METRICS);

        $kpis = [
            $this->buildKpiCard('spend', 'currency', false, $changes['spend']),
            [
                ...$this->buildKpiCard('sales', 'currency', true, $changes['sales']),
                'breakdown' => [
                    'advertised_sales' => $current['advertised_sales'],
                    'other_sales' => $current['other_sales'],
                    'advertised_share' => $current['advertised_sales_share'],
                    'other_share' => $current['other_sales_share'],
                ],
            ],
            $this->buildKpiCard('roas', 'ratio', true, $changes['roas']),
            $this->buildKpiCard('acos', 'percent', false, $changes['acos']),
            [
                ...$this->buildKpiCard('tacos', 'percent', false, $changes['tacos']),
                'store_total_sales' => $current['store_total_sales'],
                'organic_sales' => $current['organic_sales'],
            ],
            $this->buildKpiCard('ctr', 'percent', true, $changes['ctr']),
            $this->buildKpiCard('cpc', 'currency4', false, $changes['cpc']),
            $this->buildKpiCard('cvr', 'percent', true, $changes['cvr']),
        ];

        return [
            'currency' => $scope->currency,
            'attribution_window' => $scope->attributionWindow,
            'period' => $scope->periodArray(),
            'current' => $current,
            'previous' => $previous,
            'changes' => $changes,
            'kpis' => $kpis,
            'scope_summary' => $scope->scopeSummary(),
        ];
    }

    /**
     * @param  list<string>  $eventTypes
     * @return array<string, mixed>
     */
    public function trends(
        User $user,
        AnalyticsFilterCriteria $filters,
        string $granularity = 'day',
        bool $compare = false,
        array $eventTypes = [],
    ): array {
        $scope = $this->scopeService->resolve($user, $filters);

        $bucketKeys = $this->generateBucketKeys($scope->fromDate, $scope->toDate, $granularity);
        $series = $this->buildSeriesForPeriod(
            scope: $scope,
            fromDate: $scope->fromDate,
            toDate: $scope->toDate,
            bucketKeys: $bucketKeys,
            granularity: $granularity,
        );

        $totals = $this->metricsService->aggregatePeriod($scope, $scope->fromDate, $scope->toDate);
        $previousTotals = null;
        $previousSeries = [];

        if ($compare) {
            $previousTotals = $this->metricsService->aggregatePeriod($scope, $scope->previousFromDate, $scope->previousToDate);
            $previousSeries = $this->buildAlignedPreviousSeries(
                scope: $scope,
                currentBucketKeys: $bucketKeys,
                granularity: $granularity,
            );
        }

        $annotations = $this->fetchAnnotations($scope, $granularity, $eventTypes);

        return [
            'currency' => $scope->currency,
            'attribution_window' => $scope->attributionWindow,
            'granularity' => $granularity,
            'compare' => $compare,
            'period' => $scope->periodArray(),
            'totals' => $totals,
            'previous_totals' => $previousTotals,
            'series' => $series,
            'previous_series' => $previousSeries,
            'annotations' => $annotations,
        ];
    }

    /**
     * @param  array{current: int|string, previous: int|string, delta: int|string, change_pct: ?string, direction: string}  $change
     * @return array<string, mixed>
     */
    private function buildKpiCard(
        string $key,
        string $format,
        bool $higherIsBetter,
        array $change,
    ): array {
        return [
            'key' => $key,
            'format' => $format,
            'value' => $change['current'],
            'previous_value' => $change['previous'],
            'delta' => $change['delta'],
            'change_pct' => $change['change_pct'],
            'direction' => $change['direction'],
            'higher_is_better' => $higherIsBetter,
        ];
    }

    /**
     * @param  list<string>  $bucketKeys
     * @return list<array<string, mixed>>
     */
    private function buildSeriesForPeriod(
        AnalyticsScopeContext $scope,
        CarbonImmutable $fromDate,
        CarbonImmutable $toDate,
        array $bucketKeys,
        string $granularity,
    ): array {
        $accumulators = [];
        foreach ($bucketKeys as $key) {
            $accumulators[$key] = $this->emptyBucketAccumulator();
        }

        if ($scope->hasAccess && $scope->metricEntityIds !== [] && $scope->accountIds !== []) {
            $fromStr = $fromDate->format('Y-m-d');
            $toStr = $toDate->format('Y-m-d');
            $window = $scope->attributionWindow;

            $metricRows = AdDailyMetric::query()
                ->select(['metric_date', 'currency'])
                ->selectRaw('SUM(impressions) AS impressions')
                ->selectRaw('SUM(clicks) AS clicks')
                ->selectRaw('SUM(spend) AS spend')
                ->selectRaw("SUM(advertised_sales_{$window}) AS advertised_sales")
                ->selectRaw("SUM(other_sales_{$window}) AS other_sales")
                ->selectRaw("SUM(orders_{$window}) AS orders")
                ->selectRaw("SUM(units_{$window}) AS units")
                ->where('entity_type', $scope->metricEntityType)
                ->whereIn('entity_id', $scope->metricEntityIds)
                ->whereIn('account_id', $scope->accountIds)
                ->whereBetween('metric_date', [$fromStr, $toStr])
                ->groupBy(['metric_date', 'currency'])
                ->get();

            foreach ($metricRows as $row) {
                $dateStr = $this->formatDateValue($row->metric_date);
                $bucketKey = $this->bucketKeyForDate($dateStr, $granularity);

                if (! isset($accumulators[$bucketKey])) {
                    continue;
                }

                $this->accumulateMetricRow($accumulators[$bucketKey], $row, $scope, $toStr);
            }

            if ($scope->storeIds !== []) {
                $storeRows = StoreDailySale::query()
                    ->select(['metric_date', 'currency'])
                    ->selectRaw('SUM(total_sales) AS total_sales')
                    ->selectRaw('SUM(organic_sales) AS organic_sales')
                    ->whereIn('store_id', $scope->storeIds)
                    ->whereBetween('metric_date', [$fromStr, $toStr])
                    ->groupBy(['metric_date', 'currency'])
                    ->get();

                foreach ($storeRows as $row) {
                    $dateStr = $this->formatDateValue($row->metric_date);
                    $bucketKey = $this->bucketKeyForDate($dateStr, $granularity);

                    if (! isset($accumulators[$bucketKey])) {
                        continue;
                    }

                    $this->accumulateStoreRow($accumulators[$bucketKey], $row, $scope, $toStr);
                }
            }
        }

        $series = [];
        foreach ($bucketKeys as $key) {
            $acc = $accumulators[$key];
            $finalized = $this->finalizeBucket($acc, $scope->attributionWindow);
            $series[] = [
                'bucket_key' => $key,
                ...$finalized,
            ];
        }

        return $series;
    }

    /**
     * @param  list<string>  $currentBucketKeys
     * @return list<array<string, mixed>>
     */
    private function buildAlignedPreviousSeries(
        AnalyticsScopeContext $scope,
        array $currentBucketKeys,
        string $granularity,
    ): array {
        $bucketCount = count($currentBucketKeys);
        $prevBucketKeys = $this->generatePreviousBucketKeys(
            previousFrom: $scope->previousFromDate,
            previousTo: $scope->previousToDate,
            count: $bucketCount,
            granularity: $granularity,
        );

        /** @var array<string, string> $prevDateToAlignedKey */
        $prevDateToAlignedKey = [];
        for ($offset = 0; $offset < $scope->days; $offset++) {
            $curDateStr = $scope->fromDate->addDays($offset)->format('Y-m-d');
            $prevDateStr = $scope->previousFromDate->addDays($offset)->format('Y-m-d');
            $prevDateToAlignedKey[$prevDateStr] = $this->bucketKeyForDate($curDateStr, $granularity);
        }

        $accumulators = [];
        foreach ($currentBucketKeys as $alignedKey) {
            $accumulators[$alignedKey] = $this->emptyBucketAccumulator();
        }

        if ($scope->hasAccess && $scope->metricEntityIds !== [] && $scope->accountIds !== []) {
            $prevFromStr = $scope->previousFromDate->format('Y-m-d');
            $prevToStr = $scope->previousToDate->format('Y-m-d');
            $window = $scope->attributionWindow;

            $metricRows = AdDailyMetric::query()
                ->select(['metric_date', 'currency'])
                ->selectRaw('SUM(impressions) AS impressions')
                ->selectRaw('SUM(clicks) AS clicks')
                ->selectRaw('SUM(spend) AS spend')
                ->selectRaw("SUM(advertised_sales_{$window}) AS advertised_sales")
                ->selectRaw("SUM(other_sales_{$window}) AS other_sales")
                ->selectRaw("SUM(orders_{$window}) AS orders")
                ->selectRaw("SUM(units_{$window}) AS units")
                ->where('entity_type', $scope->metricEntityType)
                ->whereIn('entity_id', $scope->metricEntityIds)
                ->whereIn('account_id', $scope->accountIds)
                ->whereBetween('metric_date', [$prevFromStr, $prevToStr])
                ->groupBy(['metric_date', 'currency'])
                ->get();

            foreach ($metricRows as $row) {
                $prevDateStr = $this->formatDateValue($row->metric_date);
                $alignedKey = $prevDateToAlignedKey[$prevDateStr] ?? null;

                if ($alignedKey === null || ! isset($accumulators[$alignedKey])) {
                    continue;
                }

                $this->accumulateMetricRow($accumulators[$alignedKey], $row, $scope, $prevToStr);
            }

            if ($scope->storeIds !== []) {
                $storeRows = StoreDailySale::query()
                    ->select(['metric_date', 'currency'])
                    ->selectRaw('SUM(total_sales) AS total_sales')
                    ->selectRaw('SUM(organic_sales) AS organic_sales')
                    ->whereIn('store_id', $scope->storeIds)
                    ->whereBetween('metric_date', [$prevFromStr, $prevToStr])
                    ->groupBy(['metric_date', 'currency'])
                    ->get();

                foreach ($storeRows as $row) {
                    $prevDateStr = $this->formatDateValue($row->metric_date);
                    $alignedKey = $prevDateToAlignedKey[$prevDateStr] ?? null;

                    if ($alignedKey === null || ! isset($accumulators[$alignedKey])) {
                        continue;
                    }

                    $this->accumulateStoreRow($accumulators[$alignedKey], $row, $scope, $prevToStr);
                }
            }
        }

        $previousSeries = [];
        foreach ($currentBucketKeys as $index => $alignedKey) {
            $finalized = $this->finalizeBucket($accumulators[$alignedKey], $scope->attributionWindow);
            $previousSeries[] = [
                'bucket_key' => $prevBucketKeys[$index] ?? $alignedKey,
                'aligned_bucket_key' => $alignedKey,
                ...$finalized,
            ];
        }

        return $previousSeries;
    }

    /**
     * @param  list<string>  $eventTypes
     * @return list<array<string, mixed>>
     */
    private function fetchAnnotations(
        AnalyticsScopeContext $scope,
        string $granularity,
        array $eventTypes,
    ): array {
        if (! $scope->hasAccess || $scope->accountIds === []) {
            return [];
        }

        $query = AdEventAnnotation::query()
            ->with('account')
            ->whereIn('account_id', $scope->accountIds)
            ->whereBetween('event_date', [
                $scope->fromDate->format('Y-m-d'),
                $scope->toDate->format('Y-m-d'),
            ]);

        if ($eventTypes !== []) {
            $query->whereIn('event_type', $eventTypes);
        }

        if ($scope->campaignRestricted) {
            $this->applyCampaignAnnotationScope($query, $scope);
        }

        $annotations = $query
            ->orderBy('event_date')
            ->orderBy('event_at')
            ->orderBy('id')
            ->get();

        $items = [];
        foreach ($annotations as $annotation) {
            $eventDateStr = $this->formatDateValue($annotation->event_date);
            $accountName = $annotation->account?->name
                ?? $scope->accounts->get((int) $annotation->account_id)?->name;

            $items[] = [
                'id' => (int) $annotation->id,
                'account_id' => (int) $annotation->account_id,
                'account_name' => $accountName,
                'entity_type' => (string) $annotation->entity_type,
                'entity_id' => $annotation->entity_id !== null ? (int) $annotation->entity_id : null,
                'event_date' => $eventDateStr,
                'bucket_key' => $this->bucketKeyForDate($eventDateStr, $granularity),
                'event_at' => $annotation->event_at?->copy()->setTimezone('UTC')->toIso8601ZuluString(),
                'event_type' => (string) $annotation->event_type,
                'title' => (string) $annotation->title,
                'detail' => $annotation->detail,
                'actor_name' => (string) $annotation->actor_name,
            ];
        }

        return $items;
    }

    /**
     * @param  Builder<AdEventAnnotation>  $query
     */
    private function applyCampaignAnnotationScope(Builder $query, AnalyticsScopeContext $scope): void
    {
        if ($scope->adGroupIds !== []) {
            $adGroupIds = $scope->adGroupIds;
            $itemIds = $scope->skuRestricted && $scope->itemIds !== []
                ? $scope->itemIds
                : AdItem::query()->whereIn('ad_group_id', $adGroupIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $keywordIds = AdKeyword::query()->whereIn('ad_group_id', $adGroupIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $negKeywordIds = AdNegativeKeyword::query()->whereIn('ad_group_id', $adGroupIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

            $query->where(static function (Builder $sub) use ($adGroupIds, $itemIds, $keywordIds, $negKeywordIds): void {
                $sub->where(static function (Builder $q) use ($adGroupIds): void {
                    $q->where('entity_type', 'ad_group')->whereIn('entity_id', $adGroupIds);
                });

                if ($itemIds !== []) {
                    $sub->orWhere(static function (Builder $q) use ($itemIds): void {
                        $q->where('entity_type', 'item')->whereIn('entity_id', $itemIds);
                    });
                }

                if ($keywordIds !== []) {
                    $sub->orWhere(static function (Builder $q) use ($keywordIds): void {
                        $q->where('entity_type', 'keyword')->whereIn('entity_id', $keywordIds);
                    });
                }

                if ($negKeywordIds !== []) {
                    $sub->orWhere(static function (Builder $q) use ($negKeywordIds): void {
                        $q->where('entity_type', 'negative_keyword')->whereIn('entity_id', $negKeywordIds);
                    });
                }
            });

            return;
        }

        $campaignIds = $scope->campaignIds;
        if ($campaignIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($scope->skuRestricted && $scope->itemIds !== []) {
            $itemIds = $scope->itemIds;
            $adGroupIds = AdItem::query()
                ->whereIn('id', $itemIds)
                ->pluck('ad_group_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            $keywordIds = $adGroupIds !== []
                ? AdKeyword::query()->whereIn('ad_group_id', $adGroupIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all()
                : [];
        } else {
            $adGroupIds = AdGroup::query()->whereIn('campaign_id', $campaignIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $itemIds = AdItem::query()->whereIn('campaign_id', $campaignIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $keywordIds = AdKeyword::query()->whereIn('campaign_id', $campaignIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        }

        $negKeywordIds = AdNegativeKeyword::query()->whereIn('campaign_id', $campaignIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $dssLineItemIds = DssLineItem::query()->whereIn('campaign_id', $campaignIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $query->where(static function (Builder $sub) use ($campaignIds, $adGroupIds, $itemIds, $keywordIds, $negKeywordIds, $dssLineItemIds): void {
            $sub->where(static function (Builder $q) use ($campaignIds): void {
                $q->where('entity_type', 'campaign')->whereIn('entity_id', $campaignIds);
            });

            if ($adGroupIds !== []) {
                $sub->orWhere(static function (Builder $q) use ($adGroupIds): void {
                    $q->where('entity_type', 'ad_group')->whereIn('entity_id', $adGroupIds);
                });
            }

            if ($itemIds !== []) {
                $sub->orWhere(static function (Builder $q) use ($itemIds): void {
                    $q->where('entity_type', 'item')->whereIn('entity_id', $itemIds);
                });
            }

            if ($keywordIds !== []) {
                $sub->orWhere(static function (Builder $q) use ($keywordIds): void {
                    $q->where('entity_type', 'keyword')->whereIn('entity_id', $keywordIds);
                });
            }

            if ($negKeywordIds !== []) {
                $sub->orWhere(static function (Builder $q) use ($negKeywordIds): void {
                    $q->where('entity_type', 'negative_keyword')->whereIn('entity_id', $negKeywordIds);
                });
            }

            if ($dssLineItemIds !== []) {
                $sub->orWhere(static function (Builder $q) use ($dssLineItemIds): void {
                    $q->where('entity_type', 'dss_line_item')->whereIn('entity_id', $dssLineItemIds);
                });
            }
        });
    }

    /**
     * @return list<string>
     */
    private function generateBucketKeys(CarbonImmutable $fromDate, CarbonImmutable $toDate, string $granularity): array
    {
        $keys = [];

        if ($granularity === 'week') {
            $cursor = $fromDate->startOfWeek(CarbonInterface::MONDAY);
            $end = $toDate->startOfWeek(CarbonInterface::MONDAY);

            while ($cursor->lte($end)) {
                $keys[] = $cursor->format('Y-m-d');
                $cursor = $cursor->addWeek();
            }

            return $keys;
        }

        if ($granularity === 'month') {
            $cursor = $fromDate->startOfMonth();
            $end = $toDate->startOfMonth();

            while ($cursor->lte($end)) {
                $keys[] = $cursor->format('Y-m');
                $cursor = $cursor->addMonth();
            }

            return $keys;
        }

        $cursor = $fromDate->startOfDay();
        $end = $toDate->startOfDay();

        while ($cursor->lte($end)) {
            $keys[] = $cursor->format('Y-m-d');
            $cursor = $cursor->addDay();
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function generatePreviousBucketKeys(
        CarbonImmutable $previousFrom,
        CarbonImmutable $previousTo,
        int $count,
        string $granularity,
    ): array {
        if ($count <= 0) {
            return [];
        }

        if ($granularity === 'day') {
            $keys = [];
            for ($i = 0; $i < $count; $i++) {
                $keys[] = $previousFrom->addDays($i)->format('Y-m-d');
            }

            return $keys;
        }

        if ($granularity === 'week') {
            $endWeek = $previousTo->startOfWeek(CarbonInterface::MONDAY);
            $keys = [];
            for ($i = 0; $i < $count; $i++) {
                $keys[] = $endWeek->subWeeks($count - 1 - $i)->format('Y-m-d');
            }

            return $keys;
        }

        $endMonth = $previousTo->startOfMonth();
        $keys = [];
        for ($i = 0; $i < $count; $i++) {
            $keys[] = $endMonth->subMonths($count - 1 - $i)->format('Y-m');
        }

        return $keys;
    }

    private function bucketKeyForDate(string $dateStr, string $granularity): string
    {
        $date = CarbonImmutable::parse($dateStr, 'UTC');

        return match ($granularity) {
            'week' => $date->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d'),
            'month' => $date->format('Y-m'),
            default => $date->format('Y-m-d'),
        };
    }

    private function formatDateValue(mixed $value): string
    {
        if ($value instanceof CarbonInterface) {
            return $value->format('Y-m-d');
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->format('Y-m-d');
    }

    /**
     * @return array{
     *     impressions: int,
     *     clicks: int,
     *     orders: int,
     *     units: int,
     *     spend6: string,
     *     adv6: string,
     *     other6: string,
     *     storeTotal6: string,
     *     organic6: string,
     * }
     */
    private function emptyBucketAccumulator(): array
    {
        return [
            'impressions' => 0,
            'clicks' => 0,
            'orders' => 0,
            'units' => 0,
            'spend6' => '0.000000',
            'adv6' => '0.000000',
            'other6' => '0.000000',
            'storeTotal6' => '0.000000',
            'organic6' => '0.000000',
        ];
    }

    /**
     * @param  array<string, mixed>  $acc
     */
    private function accumulateMetricRow(array &$acc, AdDailyMetric $row, AnalyticsScopeContext $scope, string $asOfDate): void
    {
        $rowCurrency = strtoupper(trim((string) $row->currency));

        $acc['impressions'] += (int) $row->impressions;
        $acc['clicks'] += (int) $row->clicks;
        $acc['orders'] += (int) $row->orders;
        $acc['units'] += (int) $row->units;

        $acc['spend6'] = bcadd(
            (string) $acc['spend6'],
            $this->currencyService->convertAmount((string) $row->spend, $rowCurrency, $scope->currency, $scope->tenantId, $asOfDate, 6),
            6,
        );
        $acc['adv6'] = bcadd(
            (string) $acc['adv6'],
            $this->currencyService->convertAmount((string) $row->advertised_sales, $rowCurrency, $scope->currency, $scope->tenantId, $asOfDate, 6),
            6,
        );
        $acc['other6'] = bcadd(
            (string) $acc['other6'],
            $this->currencyService->convertAmount((string) $row->other_sales, $rowCurrency, $scope->currency, $scope->tenantId, $asOfDate, 6),
            6,
        );
    }

    /**
     * @param  array<string, mixed>  $acc
     */
    private function accumulateStoreRow(array &$acc, StoreDailySale $row, AnalyticsScopeContext $scope, string $asOfDate): void
    {
        $rowCurrency = strtoupper(trim((string) $row->currency));

        $acc['storeTotal6'] = bcadd(
            (string) $acc['storeTotal6'],
            $this->currencyService->convertAmount((string) $row->total_sales, $rowCurrency, $scope->currency, $scope->tenantId, $asOfDate, 6),
            6,
        );
        $acc['organic6'] = bcadd(
            (string) $acc['organic6'],
            $this->currencyService->convertAmount((string) $row->organic_sales, $rowCurrency, $scope->currency, $scope->tenantId, $asOfDate, 6),
            6,
        );
    }

    /**
     * @param  array<string, mixed>  $acc
     * @return array<string, mixed>
     */
    private function finalizeBucket(array $acc, string $window): array
    {
        $storeTotal = $this->currencyService->roundMonetary((string) $acc['storeTotal6'], 2);
        $organicSales = $this->currencyService->roundMonetary((string) $acc['organic6'], 2);

        return $this->metricsService->finalizeMetrics(
            impressions: (int) $acc['impressions'],
            clicks: (int) $acc['clicks'],
            orders: (int) $acc['orders'],
            units: (int) $acc['units'],
            spend6: (string) $acc['spend6'],
            advSales6: (string) $acc['adv6'],
            otherSales6: (string) $acc['other6'],
            storeTotalSales: $storeTotal,
            organicSales: $organicSales,
            window: $window,
        );
    }
}
