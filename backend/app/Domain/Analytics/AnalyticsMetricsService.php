<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Models\AdDailyMetric;
use App\Models\StoreDailySale;
use App\Support\MetricsCalculator;
use Carbon\CarbonImmutable;

class AnalyticsMetricsService
{
    /**
     * @var list<string>
     */
    public const array INTEGER_METRICS = [
        'impressions',
        'clicks',
        'orders',
        'units',
    ];

    /**
     * @var list<string>
     */
    public const array SCALE_4_METRICS = [
        'roas',
        'cpc',
        'cpm',
    ];

    public function __construct(
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AnalyticsCurrencyService $currencyService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function aggregatePeriod(
        AnalyticsScopeContext $scope,
        CarbonImmutable $fromDate,
        CarbonImmutable $toDate,
    ): array {
        $fromStr = $fromDate->format('Y-m-d');
        $toStr = $toDate->format('Y-m-d');
        $window = $scope->attributionWindow;

        if (! $scope->hasAccess || $scope->metricEntityIds === [] || $scope->accountIds === []) {
            return $this->finalizeMetrics(
                impressions: 0,
                clicks: 0,
                orders: 0,
                units: 0,
                spend6: '0.000000',
                advSales6: '0.000000',
                otherSales6: '0.000000',
                storeTotalSales: '0.00',
                organicSales: '0.00',
                window: $window,
            );
        }

        $rows = AdDailyMetric::query()
            ->select(['currency'])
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
            ->groupBy(['currency'])
            ->get();

        $impressions = 0;
        $clicks = 0;
        $orders = 0;
        $units = 0;
        $spend6 = '0.000000';
        $advSales6 = '0.000000';
        $otherSales6 = '0.000000';

        foreach ($rows as $row) {
            $rowCurrency = strtoupper(trim((string) $row->currency));

            $impressions += (int) $row->impressions;
            $clicks += (int) $row->clicks;
            $orders += (int) $row->orders;
            $units += (int) $row->units;

            $spend6 = bcadd(
                $spend6,
                $this->currencyService->convertAmount((string) $row->spend, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6),
                6,
            );
            $advSales6 = bcadd(
                $advSales6,
                $this->currencyService->convertAmount((string) $row->advertised_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6),
                6,
            );
            $otherSales6 = bcadd(
                $otherSales6,
                $this->currencyService->convertAmount((string) $row->other_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6),
                6,
            );
        }

        $storeSales = $this->aggregateStoreSales(
            storeIds: $scope->storeIds,
            fromDate: $fromStr,
            toDate: $toStr,
            targetCurrency: $scope->currency,
            tenantId: $scope->tenantId,
        );

        return $this->finalizeMetrics(
            impressions: $impressions,
            clicks: $clicks,
            orders: $orders,
            units: $units,
            spend6: $spend6,
            advSales6: $advSales6,
            otherSales6: $otherSales6,
            storeTotalSales: $storeSales['store_total_sales'],
            organicSales: $storeSales['organic_sales'],
            window: $window,
        );
    }

    /**
     * @param  list<int>  $storeIds
     * @return array{store_total_sales: string, organic_sales: string}
     */
    public function aggregateStoreSales(
        array $storeIds,
        string $fromDate,
        string $toDate,
        string $targetCurrency,
        ?int $tenantId,
    ): array {
        $uniqueStoreIds = array_values(array_unique(array_filter(
            $storeIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($uniqueStoreIds === []) {
            return [
                'store_total_sales' => '0.00',
                'organic_sales' => '0.00',
            ];
        }

        $rows = StoreDailySale::query()
            ->select(['currency'])
            ->selectRaw('SUM(total_sales) AS total_sales')
            ->selectRaw('SUM(organic_sales) AS organic_sales')
            ->whereIn('store_id', $uniqueStoreIds)
            ->whereBetween('metric_date', [$fromDate, $toDate])
            ->groupBy(['currency'])
            ->get();

        $total6 = '0.000000';
        $organic6 = '0.000000';

        foreach ($rows as $row) {
            $rowCurrency = strtoupper(trim((string) $row->currency));

            $total6 = bcadd(
                $total6,
                $this->currencyService->convertAmount((string) $row->total_sales, $rowCurrency, $targetCurrency, $tenantId, $toDate, 6),
                6,
            );
            $organic6 = bcadd(
                $organic6,
                $this->currencyService->convertAmount((string) $row->organic_sales, $rowCurrency, $targetCurrency, $tenantId, $toDate, 6),
                6,
            );
        }

        return [
            'store_total_sales' => $this->currencyService->roundMonetary($total6, 2),
            'organic_sales' => $this->currencyService->roundMonetary($organic6, 2),
        ];
    }

    /**
     * @param  list<int>  $storeIds
     * @return array<int, array{store_total_sales: string, organic_sales: string}>
     */
    public function aggregateStoreSalesByStore(
        array $storeIds,
        string $fromDate,
        string $toDate,
        string $targetCurrency,
        ?int $tenantId,
    ): array {
        $uniqueStoreIds = array_values(array_unique(array_filter(
            $storeIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($uniqueStoreIds === []) {
            return [];
        }

        $rows = StoreDailySale::query()
            ->select(['store_id', 'currency'])
            ->selectRaw('SUM(total_sales) AS total_sales')
            ->selectRaw('SUM(organic_sales) AS organic_sales')
            ->whereIn('store_id', $uniqueStoreIds)
            ->whereBetween('metric_date', [$fromDate, $toDate])
            ->groupBy(['store_id', 'currency'])
            ->get();

        /** @var array<int, array{total6: string, organic6: string}> $accumulators */
        $accumulators = [];
        foreach ($uniqueStoreIds as $storeId) {
            $accumulators[$storeId] = [
                'total6' => '0.000000',
                'organic6' => '0.000000',
            ];
        }

        foreach ($rows as $row) {
            $storeId = (int) $row->store_id;
            $rowCurrency = strtoupper(trim((string) $row->currency));

            $accumulators[$storeId]['total6'] = bcadd(
                $accumulators[$storeId]['total6'],
                $this->currencyService->convertAmount((string) $row->total_sales, $rowCurrency, $targetCurrency, $tenantId, $toDate, 6),
                6,
            );
            $accumulators[$storeId]['organic6'] = bcadd(
                $accumulators[$storeId]['organic6'],
                $this->currencyService->convertAmount((string) $row->organic_sales, $rowCurrency, $targetCurrency, $tenantId, $toDate, 6),
                6,
            );
        }

        $result = [];
        foreach ($accumulators as $storeId => $acc) {
            $result[$storeId] = [
                'store_total_sales' => $this->currencyService->roundMonetary($acc['total6'], 2),
                'organic_sales' => $this->currencyService->roundMonetary($acc['organic6'], 2),
            ];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function finalizeMetrics(
        int $impressions,
        int $clicks,
        int $orders,
        int $units,
        string $spend6,
        string $advSales6,
        string $otherSales6,
        string $storeTotalSales,
        string $organicSales,
        string $window,
    ): array {
        $spend = $this->currencyService->roundMonetary($spend6, 2);
        $advertisedSales = $this->currencyService->roundMonetary($advSales6, 2);
        $otherSales = $this->currencyService->roundMonetary($otherSales6, 2);
        $sales = bcadd($advertisedSales, $otherSales, 2);

        $computed = $this->metricsCalculator->computeWindowMetrics(
            [
                'impressions' => $impressions,
                'clicks' => $clicks,
                'orders' => $orders,
                'units' => $units,
                'spend' => $spend,
                'advertised_sales' => $advertisedSales,
                'other_sales' => $otherSales,
            ],
            $window,
            $storeTotalSales,
        );

        $computed['sales'] = $sales;

        $advShare = $this->computeShare($advertisedSales, $sales);
        $otherShare = $this->computeShare($otherSales, $sales);

        return [
            ...$computed,
            'advertised_sales_share' => $advShare,
            'other_sales_share' => $otherShare,
            'store_total_sales' => $this->metricsCalculator->normalizeDecimal($storeTotalSales, 2),
            'organic_sales' => $this->metricsCalculator->normalizeDecimal($organicSales, 2),
        ];
    }

    public function computeShare(string $part, string $whole): string
    {
        if (bccomp($whole, '0.00', 2) <= 0) {
            return '0.00';
        }

        return $this->metricsCalculator->divide(bcmul($part, '100', 4), $whole, 2);
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $previous
     * @param  list<string>  $keys
     * @return array<string, array{current: int|string, previous: int|string, delta: int|string, change_pct: ?string, direction: string}>
     */
    public function computeChanges(array $current, array $previous, array $keys): array
    {
        $changes = [];

        foreach ($keys as $key) {
            $changes[$key] = $this->computeSingleChange(
                $key,
                $current[$key] ?? 0,
                $previous[$key] ?? 0,
            );
        }

        return $changes;
    }

    /**
     * @return array{current: int|string, previous: int|string, delta: int|string, change_pct: ?string, direction: string}
     */
    public function computeSingleChange(string $metricKey, int|float|string|null $curValue, int|float|string|null $prevValue): array
    {
        $isInt = in_array($metricKey, self::INTEGER_METRICS, true);
        $scale = $isInt ? 0 : (in_array($metricKey, self::SCALE_4_METRICS, true) ? 4 : 2);

        $curStr = $isInt
            ? (string) ((int) $curValue)
            : $this->metricsCalculator->normalizeDecimal($curValue, $scale);
        $prevStr = $isInt
            ? (string) ((int) $prevValue)
            : $this->metricsCalculator->normalizeDecimal($prevValue, $scale);

        $deltaStr = bcsub($curStr, $prevStr, $scale);

        if (bccomp($prevStr, '0', $scale) === 0) {
            $changePct = bccomp($curStr, '0', $scale) === 0 ? '0.00' : null;
        } else {
            $numerator = bcmul($deltaStr, '100', $scale + 4);
            $quotient = bcdiv($numerator, $prevStr, $scale + 8);
            $changePct = $this->metricsCalculator->roundHalfUp($quotient, 2);
        }

        $cmp = bccomp($deltaStr, '0', $scale);
        $direction = $cmp > 0 ? 'up' : ($cmp < 0 ? 'down' : 'flat');

        return [
            'current' => $isInt ? (int) $curStr : $curStr,
            'previous' => $isInt ? (int) $prevStr : $prevStr,
            'delta' => $isInt ? (int) $deltaStr : $deltaStr,
            'change_pct' => $changePct,
            'direction' => $direction,
        ];
    }

    public function metricScale(string $metricKey): int
    {
        if (in_array($metricKey, self::INTEGER_METRICS, true)) {
            return 0;
        }

        if (in_array($metricKey, self::SCALE_4_METRICS, true)) {
            return 4;
        }

        return 2;
    }
}
