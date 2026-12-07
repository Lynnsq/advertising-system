<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdDailyMetric;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdPlacementDailyMetric;
use App\Models\DssLineItem;
use App\Models\User;
use App\Support\MetricsCalculator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class AnalyticsExplorerService
{
    /**
     * @var list<string>
     */
    public const array DRILLDOWN_LEVELS = [
        'platform',
        'marketplace',
        'store',
        'account_type',
        'account',
        'brand',
        'product_line',
        'owner',
        'campaign',
        'ad_group',
        'keyword',
        'dss_line_item',
    ];

    /**
     * @var list<string>
     */
    public const array PLACEMENTS = [
        'search_ingrid',
        'buy_box',
        'item_page',
        'home_page',
        'search_carousel',
    ];

    /**
     * @var list<string>
     */
    public const array DEVICES = [
        'desktop',
        'mobile',
        'app',
    ];

    /**
     * @var list<string>
     */
    private const array COST_EFFICIENCY_METRICS = [
        'acos',
        'tacos',
        'cpc',
        'cpm',
    ];

    public function __construct(
        private readonly AnalyticsScopeService $scopeService,
        private readonly AnalyticsMetricsService $metricsService,
        private readonly AnalyticsCurrencyService $currencyService,
        private readonly MetricsCalculator $metricsCalculator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function drilldown(
        User $user,
        AnalyticsFilterCriteria $filters,
        string $level = 'platform',
        string $sortBy = 'spend',
        string $sortDir = 'desc',
        ?string $keyword = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        $scope = $this->scopeService->resolve($user, $filters);
        $nextLevel = $this->resolveNextDrilldownLevel($level);
        $normalizedKeyword = is_string($keyword) && trim($keyword) !== '' ? trim($keyword) : null;

        if (! $scope->hasAccess) {
            $emptySummary = $this->metricsService->finalizeMetrics(0, 0, 0, 0, '0.000000', '0.000000', '0.000000', '0.00', '0.00', $scope->attributionWindow);

            return [
                'currency' => $scope->currency,
                'attribution_window' => $scope->attributionWindow,
                'level' => $level,
                'next_level' => $nextLevel,
                'available_levels' => self::DRILLDOWN_LEVELS,
                'period' => $scope->periodArray(),
                'summary' => $emptySummary,
                'items' => [],
                'pagination' => [
                    'current_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'last_page' => 1,
                ],
            ];
        }

        $fromStr = $scope->fromDate->format('Y-m-d');
        $toStr = $scope->toDate->format('Y-m-d');
        $storeSalesMap = $this->metricsService->aggregateStoreSalesByStore(
            storeIds: $scope->storeIds,
            fromDate: $fromStr,
            toDate: $toStr,
            targetCurrency: $scope->currency,
            tenantId: $scope->tenantId,
        );

        $rawItems = in_array($level, ['campaign', 'ad_group', 'keyword', 'dss_line_item'], true)
            ? $this->buildEntityDrilldownItems($scope, $level, $nextLevel, $normalizedKeyword, $storeSalesMap)
            : $this->buildAccountDimensionDrilldownItems($scope, $level, $nextLevel, $normalizedKeyword, $storeSalesMap);

        $summary = $this->computeDrilldownSummary($rawItems, $storeSalesMap, $scope->attributionWindow);
        $totalSpend = (string) $summary['spend'];
        $totalSales = (string) $summary['sales'];

        $enrichedItems = [];
        foreach ($rawItems as $item) {
            /** @var array<string, mixed> $metrics */
            $metrics = $item['metrics'];
            $item['spend_share'] = $this->metricsService->computeShare((string) $metrics['spend'], $totalSpend);
            $item['sales_share'] = $this->metricsService->computeShare((string) $metrics['sales'], $totalSales);
            unset($item['_acc'], $item['_store_ids']);
            $enrichedItems[] = $item;
        }

        $sortedItems = $this->sortDrilldownItems($enrichedItems, $sortBy, $sortDir);
        $total = count($sortedItems);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min($page, $lastPage);
        $sliced = array_slice($sortedItems, ($currentPage - 1) * $perPage, $perPage);
        $paginator = new LengthAwarePaginator($sliced, $total, $perPage, $currentPage);

        return [
            'currency' => $scope->currency,
            'attribution_window' => $scope->attributionWindow,
            'level' => $level,
            'next_level' => $nextLevel,
            'available_levels' => self::DRILLDOWN_LEVELS,
            'period' => $scope->periodArray(),
            'summary' => $summary,
            'items' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function placements(User $user, AnalyticsFilterCriteria $filters): array
    {
        $scope = $this->scopeService->resolve($user, $filters, 'ad_placement_daily_metrics');
        $fromStr = $scope->fromDate->format('Y-m-d');
        $toStr = $scope->toDate->format('Y-m-d');
        $window = $scope->attributionWindow;

        $cellAcc = [];
        $placementAcc = [];
        $deviceAcc = [];
        $summaryAcc = $this->emptyMetricAccumulator();

        foreach (self::PLACEMENTS as $placement) {
            $placementAcc[$placement] = $this->emptyMetricAccumulator();
            foreach (self::DEVICES as $device) {
                $cellAcc["{$placement}|{$device}"] = $this->emptyMetricAccumulator();
            }
        }
        foreach (self::DEVICES as $device) {
            $deviceAcc[$device] = $this->emptyMetricAccumulator();
        }

        if ($scope->hasAccess && $scope->accountIds !== []) {
            $query = AdPlacementDailyMetric::query()
                ->select(['placement_type', 'device_type', 'currency'])
                ->selectRaw('SUM(impressions) AS impressions')
                ->selectRaw('SUM(clicks) AS clicks')
                ->selectRaw('SUM(spend) AS spend')
                ->selectRaw("SUM(advertised_sales_{$window}) AS advertised_sales")
                ->selectRaw("SUM(other_sales_{$window}) AS other_sales")
                ->selectRaw("SUM(orders_{$window}) AS orders")
                ->whereIn('account_id', $scope->accountIds)
                ->whereBetween('metric_date', [$fromStr, $toStr])
                ->groupBy(['placement_type', 'device_type', 'currency']);

            if ($scope->campaignRestricted && $scope->campaignIds !== []) {
                $query->whereIn('campaign_id', $scope->campaignIds);
            }

            foreach ($query->get() as $row) {
                $placement = (string) $row->placement_type;
                $device = (string) $row->device_type;
                $cellKey = "{$placement}|{$device}";

                if (! isset($cellAcc[$cellKey])) {
                    continue;
                }

                $rowCurrency = strtoupper(trim((string) $row->currency));
                $spend6 = $this->currencyService->convertAmount((string) $row->spend, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
                $adv6 = $this->currencyService->convertAmount((string) $row->advertised_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
                $other6 = $this->currencyService->convertAmount((string) $row->other_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);

                $impressions = (int) $row->impressions;
                $clicks = (int) $row->clicks;
                $orders = (int) $row->orders;

                $this->addToAccumulator($cellAcc[$cellKey], $impressions, $clicks, $orders, 0, $spend6, $adv6, $other6);
                $this->addToAccumulator($placementAcc[$placement], $impressions, $clicks, $orders, 0, $spend6, $adv6, $other6);
                $this->addToAccumulator($deviceAcc[$device], $impressions, $clicks, $orders, 0, $spend6, $adv6, $other6);
                $this->addToAccumulator($summaryAcc, $impressions, $clicks, $orders, 0, $spend6, $adv6, $other6);
            }
        }

        $storeSales = $scope->hasAccess
            ? $this->metricsService->aggregateStoreSales($scope->storeIds, $fromStr, $toStr, $scope->currency, $scope->tenantId)
            : ['store_total_sales' => '0.00', 'organic_sales' => '0.00'];

        $summary = $this->finalizeAccumulator($summaryAcc, $storeSales['store_total_sales'], $storeSales['organic_sales'], $window);
        $totalSpend = (string) $summary['spend'];
        $totalSales = (string) $summary['sales'];

        $cells = [];
        $matrix = [];
        foreach (self::PLACEMENTS as $placement) {
            $matrix[$placement] = [];
            foreach (self::DEVICES as $device) {
                $metrics = $this->finalizeAccumulator($cellAcc["{$placement}|{$device}"], $storeSales['store_total_sales'], $storeSales['organic_sales'], $window);
                $cellPayload = $this->buildPlacementRowPayload(
                    metrics: $metrics,
                    totalSpend: $totalSpend,
                    totalSales: $totalSales,
                    extra: [
                        'placement_type' => $placement,
                        'device_type' => $device,
                    ],
                );
                $cells[] = $cellPayload;
                $matrix[$placement][$device] = $cellPayload;
            }
        }

        $byPlacement = [];
        foreach (self::PLACEMENTS as $placement) {
            $metrics = $this->finalizeAccumulator($placementAcc[$placement], $storeSales['store_total_sales'], $storeSales['organic_sales'], $window);
            $byPlacement[] = $this->buildPlacementRowPayload(
                metrics: $metrics,
                totalSpend: $totalSpend,
                totalSales: $totalSales,
                extra: [
                    'placement_type' => $placement,
                ],
            );
        }

        $byDevice = [];
        foreach (self::DEVICES as $device) {
            $metrics = $this->finalizeAccumulator($deviceAcc[$device], $storeSales['store_total_sales'], $storeSales['organic_sales'], $window);
            $byDevice[] = $this->buildPlacementRowPayload(
                metrics: $metrics,
                totalSpend: $totalSpend,
                totalSales: $totalSales,
                extra: [
                    'device_type' => $device,
                ],
            );
        }

        return [
            'currency' => $scope->currency,
            'attribution_window' => $window,
            'period' => $scope->periodArray(),
            'placements' => self::PLACEMENTS,
            'devices' => self::DEVICES,
            'summary' => $summary,
            'cells' => $cells,
            'matrix' => $matrix,
            'by_placement' => $byPlacement,
            'by_device' => $byDevice,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function quadrant(
        User $user,
        AnalyticsFilterCriteria $filters,
        string $entityType = 'campaign',
        string $mode = 'spend_roas',
        ?string $xMetricOverride = null,
        ?string $yMetricOverride = null,
        ?string $xBenchmarkOverride = null,
        ?string $yBenchmarkOverride = null,
        int $limit = 100,
    ): array {
        $scope = $this->scopeService->resolve($user, $filters);

        [$defaultX, $defaultY, $sizeMetric] = match ($mode) {
            'spend_acos' => ['spend', 'acos', 'sales'],
            'clicks_cvr' => ['clicks', 'cvr', 'orders'],
            default => ['spend', 'roas', 'sales'],
        };

        $xMetric = $xMetricOverride !== null && $xMetricOverride !== '' ? $xMetricOverride : $defaultX;
        $yMetric = $yMetricOverride !== null && $yMetricOverride !== '' ? $yMetricOverride : $defaultY;
        $higherYIsBetter = ! in_array($yMetric, self::COST_EFFICIENCY_METRICS, true);

        $xScale = $this->metricsService->metricScale($xMetric);
        $yScale = $this->metricsService->metricScale($yMetric);
        $xBenchScale = $xScale === 0 ? 2 : $xScale;
        $yBenchScale = $yScale === 0 ? 2 : $yScale;

        $quadrantCounts = [
            'star' => 0,
            'potential' => 0,
            'waste' => 0,
            'observe' => 0,
            'total' => 0,
        ];

        if (! $scope->hasAccess) {
            $emptySummary = $this->metricsService->finalizeMetrics(0, 0, 0, 0, '0.000000', '0.000000', '0.000000', '0.00', '0.00', $scope->attributionWindow);

            return [
                'currency' => $scope->currency,
                'attribution_window' => $scope->attributionWindow,
                'period' => $scope->periodArray(),
                'entity_type' => $entityType,
                'mode' => $mode,
                'x_metric' => $xMetric,
                'y_metric' => $yMetric,
                'size_metric' => $sizeMetric,
                'higher_y_is_better' => $higherYIsBetter,
                'x_benchmark' => $xBenchmarkOverride !== null
                    ? $this->metricsCalculator->normalizeDecimal($xBenchmarkOverride, $xBenchScale)
                    : $this->metricsCalculator->roundHalfUp('0', $xBenchScale),
                'y_benchmark' => $yBenchmarkOverride !== null
                    ? $this->metricsCalculator->normalizeDecimal($yBenchmarkOverride, $yBenchScale)
                    : $this->metricsCalculator->roundHalfUp('0', $yBenchScale),
                'benchmark_source' => [
                    'x' => $xBenchmarkOverride !== null ? 'custom' : 'mean',
                    'y' => $yBenchmarkOverride !== null ? 'custom' : 'weighted_total',
                ],
                'summary' => $emptySummary,
                'quadrant_counts' => $quadrantCounts,
                'items' => [],
            ];
        }

        $fromStr = $scope->fromDate->format('Y-m-d');
        $toStr = $scope->toDate->format('Y-m-d');
        $storeSalesMap = $this->metricsService->aggregateStoreSalesByStore(
            storeIds: $scope->storeIds,
            fromDate: $fromStr,
            toDate: $toStr,
            targetCurrency: $scope->currency,
            tenantId: $scope->tenantId,
        );

        $entities = $this->resolveQuadrantEntities($scope, $entityType);

        if ($entities === []) {
            $emptySummary = $this->metricsService->finalizeMetrics(0, 0, 0, 0, '0.000000', '0.000000', '0.000000', '0.00', '0.00', $scope->attributionWindow);

            return [
                'currency' => $scope->currency,
                'attribution_window' => $scope->attributionWindow,
                'period' => $scope->periodArray(),
                'entity_type' => $entityType,
                'mode' => $mode,
                'x_metric' => $xMetric,
                'y_metric' => $yMetric,
                'size_metric' => $sizeMetric,
                'higher_y_is_better' => $higherYIsBetter,
                'x_benchmark' => $xBenchmarkOverride !== null
                    ? $this->metricsCalculator->normalizeDecimal($xBenchmarkOverride, $xBenchScale)
                    : $this->metricsCalculator->roundHalfUp('0', $xBenchScale),
                'y_benchmark' => $yBenchmarkOverride !== null
                    ? $this->metricsCalculator->normalizeDecimal($yBenchmarkOverride, $yBenchScale)
                    : $this->metricsCalculator->roundHalfUp('0', $yBenchScale),
                'benchmark_source' => [
                    'x' => $xBenchmarkOverride !== null ? 'custom' : 'mean',
                    'y' => $yBenchmarkOverride !== null ? 'custom' : 'weighted_total',
                ],
                'summary' => $emptySummary,
                'quadrant_counts' => $quadrantCounts,
                'items' => [],
            ];
        }

        $entityIds = array_keys($entities);
        if ($entityType === 'account' && $scope->campaignRestricted) {
            $metricsAccByEntity = $this->aggregateRestrictedAccountMetrics($scope);
        } elseif ($entityType === 'campaign' && $scope->skuRestricted) {
            $metricsAccByEntity = $this->aggregateSkuItemMetricsByParent($scope, 'campaign_id', $entityIds);
        } elseif ($entityType === 'ad_group' && $scope->skuRestricted) {
            $metricsAccByEntity = $this->aggregateSkuItemMetricsByParent($scope, 'ad_group_id', $entityIds);
        } elseif ($entityType === 'campaign' && $scope->adGroupIds !== []) {
            $metricsAccByEntity = [];
            foreach ($entityIds as $cid) {
                $metricsAccByEntity[$cid] = $this->emptyMetricAccumulator();
            }
            $accByAdGroup = $this->aggregateEntityMetricsByEntityId('ad_group', $scope->adGroupIds, $scope);
            foreach ($scope->adGroups as $adGroup) {
                $cid = (int) $adGroup->campaign_id;
                $agAcc = $accByAdGroup[(int) $adGroup->id] ?? null;
                if ($agAcc !== null && isset($metricsAccByEntity[$cid])) {
                    $this->addToAccumulator(
                        $metricsAccByEntity[$cid],
                        $agAcc['impressions'],
                        $agAcc['clicks'],
                        $agAcc['orders'],
                        $agAcc['units'],
                        $agAcc['spend6'],
                        $agAcc['adv6'],
                        $agAcc['other6'],
                    );
                }
            }
        } else {
            $metricsAccByEntity = $this->aggregateEntityMetricsByEntityId(
                entityType: $entityType,
                entityIds: $entityIds,
                scope: $scope,
            );
        }

        $rows = [];
        foreach ($entities as $id => $entityMeta) {
            $acc = $metricsAccByEntity[$id] ?? $this->emptyMetricAccumulator();
            $storeId = (int) $entityMeta['store_id'];
            $storeSales = $storeSalesMap[$storeId] ?? ['store_total_sales' => '0.00', 'organic_sales' => '0.00'];
            $metrics = $this->finalizeAccumulator($acc, $storeSales['store_total_sales'], $storeSales['organic_sales'], $scope->attributionWindow);

            $rows[] = [
                'entity_id' => $id,
                'dimension_key' => (string) $id,
                'label' => $entityMeta['label'],
                'code' => $entityMeta['code'],
                'meta' => $entityMeta['meta'],
                'metrics' => $metrics,
                '_acc' => $acc,
                '_store_id' => $storeId,
            ];
        }

        // Order by X metric descending (then spend descending, then entity_id ascending) and cap at $limit.
        usort($rows, static function (array $left, array $right) use ($xMetric): int {
            $leftX = (string) ($left['metrics'][$xMetric] ?? '0');
            $rightX = (string) ($right['metrics'][$xMetric] ?? '0');
            $cmpX = bccomp($rightX, $leftX, 6);
            if ($cmpX !== 0) {
                return $cmpX;
            }

            $cmpSpend = bccomp((string) ($right['metrics']['spend'] ?? '0'), (string) ($left['metrics']['spend'] ?? '0'), 6);
            if ($cmpSpend !== 0) {
                return $cmpSpend;
            }

            return $left['entity_id'] <=> $right['entity_id'];
        });

        $plotted = array_slice($rows, 0, $limit);
        $summaryAcc = $this->emptyMetricAccumulator();
        $plottedStoreIds = [];
        $sumX = '0.000000';

        foreach ($plotted as $point) {
            $acc = $point['_acc'];
            $this->addToAccumulator(
                $summaryAcc,
                $acc['impressions'],
                $acc['clicks'],
                $acc['orders'],
                $acc['units'],
                $acc['spend6'],
                $acc['adv6'],
                $acc['other6'],
            );
            if ($point['_store_id'] > 0) {
                $plottedStoreIds[$point['_store_id']] = true;
            }
            $sumX = bcadd($sumX, $this->metricsCalculator->parseRawDecimal($point['metrics'][$xMetric] ?? 0), 6);
        }

        $summaryStoreTotal6 = '0.000000';
        $summaryOrganic6 = '0.000000';
        foreach (array_keys($plottedStoreIds) as $storeId) {
            $storeData = $storeSalesMap[$storeId] ?? null;
            if ($storeData !== null) {
                $summaryStoreTotal6 = bcadd($summaryStoreTotal6, $storeData['store_total_sales'], 6);
                $summaryOrganic6 = bcadd($summaryOrganic6, $storeData['organic_sales'], 6);
            }
        }

        $summary = $this->finalizeAccumulator(
            $summaryAcc,
            $this->currencyService->roundMonetary($summaryStoreTotal6, 2),
            $this->currencyService->roundMonetary($summaryOrganic6, 2),
            $scope->attributionWindow,
        );

        $pointCount = count($plotted);
        $xBenchmark = $xBenchmarkOverride !== null
            ? $this->metricsCalculator->normalizeDecimal($xBenchmarkOverride, $xBenchScale)
            : ($pointCount > 0 ? $this->metricsCalculator->divide($sumX, (string) $pointCount, $xBenchScale) : $this->metricsCalculator->roundHalfUp('0', $xBenchScale));

        $yBenchmark = $yBenchmarkOverride !== null
            ? $this->metricsCalculator->normalizeDecimal($yBenchmarkOverride, $yBenchScale)
            : $this->metricsCalculator->normalizeDecimal($summary[$yMetric] ?? '0', $yBenchScale);

        $items = [];
        foreach ($plotted as $point) {
            $metrics = $point['metrics'];
            $xValue = $metrics[$xMetric] ?? 0;
            $yValue = $metrics[$yMetric] ?? 0;
            $sizeValue = $metrics[$sizeMetric] ?? 0;

            $xStr = $xScale === 0 ? (string) ((int) $xValue) : $this->metricsCalculator->normalizeDecimal($xValue, $xScale);
            $yStr = $yScale === 0 ? (string) ((int) $yValue) : $this->metricsCalculator->normalizeDecimal($yValue, $yScale);

            $highX = bccomp($xStr, $xBenchmark, 6) >= 0;
            $goodY = $higherYIsBetter
                ? bccomp($yStr, $yBenchmark, 6) >= 0
                : bccomp($yStr, $yBenchmark, 6) <= 0;

            $quadrant = match (true) {
                $highX && $goodY => 'star',
                ! $highX && $goodY => 'potential',
                $highX && ! $goodY => 'waste',
                default => 'observe',
            };

            $quadrantCounts[$quadrant]++;
            $quadrantCounts['total']++;

            $items[] = [
                'entity_id' => $point['entity_id'],
                'dimension_key' => $point['dimension_key'],
                'label' => $point['label'],
                'code' => $point['code'],
                'x' => $xScale === 0 ? (int) $xValue : $xStr,
                'y' => $yScale === 0 ? (int) $yValue : $yStr,
                'size' => $this->metricsService->metricScale($sizeMetric) === 0
                    ? (int) $sizeValue
                    : $this->metricsCalculator->normalizeDecimal($sizeValue, $this->metricsService->metricScale($sizeMetric)),
                'quadrant' => $quadrant,
                'metrics' => $metrics,
                'meta' => $point['meta'],
            ];
        }

        return [
            'currency' => $scope->currency,
            'attribution_window' => $scope->attributionWindow,
            'period' => $scope->periodArray(),
            'entity_type' => $entityType,
            'mode' => $mode,
            'x_metric' => $xMetric,
            'y_metric' => $yMetric,
            'size_metric' => $sizeMetric,
            'higher_y_is_better' => $higherYIsBetter,
            'x_benchmark' => $xBenchmark,
            'y_benchmark' => $yBenchmark,
            'benchmark_source' => [
                'x' => $xBenchmarkOverride !== null ? 'custom' : 'mean',
                'y' => $yBenchmarkOverride !== null ? 'custom' : 'weighted_total',
            ],
            'summary' => $summary,
            'quadrant_counts' => $quadrantCounts,
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function funnel(User $user, AnalyticsFilterCriteria $filters): array
    {
        $scope = $this->scopeService->resolve($user, $filters);

        $totals = $this->metricsService->aggregatePeriod($scope, $scope->fromDate, $scope->toDate);
        $previousTotals = $this->metricsService->aggregatePeriod($scope, $scope->previousFromDate, $scope->previousToDate);

        $impressions = (int) $totals['impressions'];
        $clicks = (int) $totals['clicks'];
        $orders = (int) $totals['orders'];
        $units = (int) $totals['units'];
        $spend = (string) $totals['spend'];
        $sales = (string) $totals['sales'];

        $ctr = (string) $totals['ctr'];
        $cvr = (string) $totals['cvr'];
        $impressionToOrderRate = $this->metricsCalculator->divide(bcmul((string) $orders, '100', 0), (string) $impressions, 4);
        $unitsPerOrder = $this->metricsCalculator->divide((string) $units, (string) $orders, 2);
        $aov = $this->metricsCalculator->divide($sales, (string) $orders, 2);
        $costPerOrder = $this->metricsCalculator->divide($spend, (string) $orders, 2);
        $revenuePerClick = $this->metricsCalculator->divide($sales, (string) $clicks, 4);

        $changes = $this->metricsService->computeChanges(
            $totals,
            $previousTotals,
            ['impressions', 'clicks', 'orders', 'units', 'sales'],
        );

        $stages = [
            [
                'key' => 'impressions',
                'value' => $changes['impressions']['current'],
                'previous_value' => $changes['impressions']['previous'],
                'delta' => $changes['impressions']['delta'],
                'change_pct' => $changes['impressions']['change_pct'],
                'direction' => $changes['impressions']['direction'],
                'step_conversion_rate' => null,
                'cumulative_conversion_rate' => $impressions > 0 ? '100.00' : '0.00',
            ],
            [
                'key' => 'clicks',
                'value' => $changes['clicks']['current'],
                'previous_value' => $changes['clicks']['previous'],
                'delta' => $changes['clicks']['delta'],
                'change_pct' => $changes['clicks']['change_pct'],
                'direction' => $changes['clicks']['direction'],
                'step_conversion_rate' => $ctr,
                'cumulative_conversion_rate' => $ctr,
            ],
            [
                'key' => 'orders',
                'value' => $changes['orders']['current'],
                'previous_value' => $changes['orders']['previous'],
                'delta' => $changes['orders']['delta'],
                'change_pct' => $changes['orders']['change_pct'],
                'direction' => $changes['orders']['direction'],
                'step_conversion_rate' => $cvr,
                'cumulative_conversion_rate' => $impressionToOrderRate,
            ],
            [
                'key' => 'units',
                'value' => $changes['units']['current'],
                'previous_value' => $changes['units']['previous'],
                'delta' => $changes['units']['delta'],
                'change_pct' => $changes['units']['change_pct'],
                'direction' => $changes['units']['direction'],
                'step_conversion_rate' => null,
                'cumulative_conversion_rate' => null,
                'units_per_order' => $unitsPerOrder,
            ],
            [
                'key' => 'sales',
                'value' => $changes['sales']['current'],
                'previous_value' => $changes['sales']['previous'],
                'delta' => $changes['sales']['delta'],
                'change_pct' => $changes['sales']['change_pct'],
                'direction' => $changes['sales']['direction'],
                'step_conversion_rate' => null,
                'cumulative_conversion_rate' => null,
                'advertised_sales' => $totals['advertised_sales'],
                'other_sales' => $totals['other_sales'],
                'advertised_sales_share' => $totals['advertised_sales_share'],
                'other_sales_share' => $totals['other_sales_share'],
                'aov' => $aov,
                'currency' => $scope->currency,
            ],
        ];

        return [
            'currency' => $scope->currency,
            'attribution_window' => $scope->attributionWindow,
            'period' => $scope->periodArray(),
            'totals' => $totals,
            'previous_totals' => $previousTotals,
            'stages' => $stages,
            'conversions' => [
                'ctr' => $ctr,
                'cvr' => $cvr,
                'impression_to_order_rate' => $impressionToOrderRate,
                'units_per_order' => $unitsPerOrder,
                'aov' => $aov,
                'cost_per_order' => $costPerOrder,
                'revenue_per_click' => $revenuePerClick,
            ],
        ];
    }

    /**
     * @param  array<int, array{store_total_sales: string, organic_sales: string}>  $storeSalesMap
     * @return list<array<string, mixed>>
     */
    private function buildAccountDimensionDrilldownItems(
        AnalyticsScopeContext $scope,
        string $level,
        ?string $nextLevel,
        ?string $keyword,
        array $storeSalesMap,
    ): array {
        $fromStr = $scope->fromDate->format('Y-m-d');
        $toStr = $scope->toDate->format('Y-m-d');
        $window = $scope->attributionWindow;

        $metricQuery = AdDailyMetric::query()
            ->selectRaw(($scope->campaignRestricted ? 'account_id' : 'entity_id').' AS target_account_id')
            ->addSelect('currency')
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
            ->groupBy([
                $scope->campaignRestricted ? 'account_id' : 'entity_id',
                'currency',
            ]);

        /** @var array<int, array<string, mixed>> $accByAccountId */
        $accByAccountId = [];
        foreach ($scope->accountIds as $accountId) {
            $accByAccountId[$accountId] = $this->emptyMetricAccumulator();
        }

        foreach ($metricQuery->get() as $row) {
            $accountId = (int) $row->target_account_id;
            if (! isset($accByAccountId[$accountId])) {
                continue;
            }

            $rowCurrency = strtoupper(trim((string) $row->currency));
            $spend6 = $this->currencyService->convertAmount((string) $row->spend, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
            $adv6 = $this->currencyService->convertAmount((string) $row->advertised_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
            $other6 = $this->currencyService->convertAmount((string) $row->other_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);

            $this->addToAccumulator(
                $accByAccountId[$accountId],
                (int) $row->impressions,
                (int) $row->clicks,
                (int) $row->orders,
                (int) $row->units,
                $spend6,
                $adv6,
                $other6,
            );
        }

        /** @var array<string, array<string, mixed>> $buckets */
        $buckets = [];

        foreach ($scope->accounts as $account) {
            $descriptor = $this->describeAccountDimension($account, $level);
            $dimensionKey = $descriptor['dimension_key'];

            if (! isset($buckets[$dimensionKey])) {
                $buckets[$dimensionKey] = [
                    'dimension_key' => $dimensionKey,
                    'dimension_id' => $descriptor['dimension_id'],
                    'label' => $descriptor['label'],
                    'code' => $descriptor['code'],
                    'level' => $level,
                    'next_level' => $nextLevel,
                    'filter_param' => $descriptor['filter_param'],
                    'filter_value' => $descriptor['filter_value'],
                    'meta' => $descriptor['meta'],
                    '_accounts_count' => 0,
                    '_store_ids' => [],
                    '_acc' => $this->emptyMetricAccumulator(),
                ];
            }

            $buckets[$dimensionKey]['_accounts_count']++;
            if ((int) $account->store_id > 0) {
                $buckets[$dimensionKey]['_store_ids'][(int) $account->store_id] = true;
            }

            $accountAcc = $accByAccountId[(int) $account->id] ?? $this->emptyMetricAccumulator();
            $this->addToAccumulator(
                $buckets[$dimensionKey]['_acc'],
                $accountAcc['impressions'],
                $accountAcc['clicks'],
                $accountAcc['orders'],
                $accountAcc['units'],
                $accountAcc['spend6'],
                $accountAcc['adv6'],
                $accountAcc['other6'],
            );
        }

        $items = [];
        foreach ($buckets as $bucket) {
            if ($keyword !== null && ! $this->matchesKeyword($keyword, [$bucket['label'], $bucket['code']])) {
                continue;
            }

            if (isset($bucket['meta']) && is_array($bucket['meta']) && array_key_exists('accounts_count', $bucket['meta'])) {
                $bucket['meta']['accounts_count'] = $bucket['_accounts_count'];
            }

            $storeIds = array_keys($bucket['_store_ids']);
            [$storeTotalSales, $organicSales] = $this->sumStoreSalesForIds($storeIds, $storeSalesMap);
            $bucket['metrics'] = $this->finalizeAccumulator($bucket['_acc'], $storeTotalSales, $organicSales, $window);
            unset($bucket['_accounts_count']);

            $items[] = $bucket;
        }

        return $items;
    }

    /**
     * @param  array<int, array{store_total_sales: string, organic_sales: string}>  $storeSalesMap
     * @return list<array<string, mixed>>
     */
    private function buildEntityDrilldownItems(
        AnalyticsScopeContext $scope,
        string $level,
        ?string $nextLevel,
        ?string $keyword,
        array $storeSalesMap,
    ): array {
        $items = [];

        if ($level === 'campaign') {
            $query = AdCampaign::query()
                ->with(['platform', 'adAccount.store', 'adAccount.owner'])
                ->whereIn('ad_account_id', $scope->accountIds);

            if ($scope->campaignRestricted && $scope->campaignIds !== []) {
                $query->whereIn('id', $scope->campaignIds);
            }

            if ($keyword !== null) {
                $term = '%'.$keyword.'%';
                $query->where(static function ($sub) use ($term): void {
                    $sub->where('name', 'like', $term)->orWhere('external_id', 'like', $term);
                });
            }

            /** @var Collection<int, AdCampaign> $campaigns */
            $campaigns = $query->orderBy('id')->get();
            if ($campaigns->isEmpty()) {
                return [];
            }

            $campaignIds = $campaigns->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

            if ($scope->skuRestricted) {
                $accByCampaign = $this->aggregateSkuItemMetricsByParent($scope, 'campaign_id', $campaignIds);
            } elseif ($scope->adGroupIds !== []) {
                $accByCampaign = [];
                foreach ($campaignIds as $cid) {
                    $accByCampaign[$cid] = $this->emptyMetricAccumulator();
                }

                $accByAdGroup = $this->aggregateEntityMetricsByEntityId('ad_group', $scope->adGroupIds, $scope);
                foreach ($scope->adGroups as $adGroup) {
                    $cid = (int) $adGroup->campaign_id;
                    $agAcc = $accByAdGroup[(int) $adGroup->id] ?? null;
                    if ($agAcc !== null && isset($accByCampaign[$cid])) {
                        $this->addToAccumulator(
                            $accByCampaign[$cid],
                            $agAcc['impressions'],
                            $agAcc['clicks'],
                            $agAcc['orders'],
                            $agAcc['units'],
                            $agAcc['spend6'],
                            $agAcc['adv6'],
                            $agAcc['other6'],
                        );
                    }
                }
            } else {
                $accByCampaign = $this->aggregateEntityMetricsByEntityId('campaign', $campaignIds, $scope);
            }

            foreach ($campaigns as $campaign) {
                $id = (int) $campaign->id;
                $storeId = (int) ($campaign->adAccount?->store_id ?? 0);
                $storeIds = $storeId > 0 ? [$storeId] : [];
                [$storeTotalSales, $organicSales] = $this->sumStoreSalesForIds($storeIds, $storeSalesMap);
                $acc = $accByCampaign[$id] ?? $this->emptyMetricAccumulator();

                $items[] = [
                    'dimension_key' => (string) $id,
                    'dimension_id' => $id,
                    'label' => $campaign->name,
                    'code' => $campaign->external_id,
                    'level' => 'campaign',
                    'next_level' => $campaign->campaign_type === 'dss' ? 'dss_line_item' : $nextLevel,
                    'filter_param' => 'campaign_id',
                    'filter_value' => $id,
                    'meta' => [
                        'ad_account_id' => (int) $campaign->ad_account_id,
                        'ad_account_name' => $campaign->adAccount?->name,
                        'campaign_type' => $campaign->campaign_type,
                        'targeting_type' => $campaign->targeting_type,
                        'status' => $campaign->status,
                        'marketplace' => $campaign->adAccount?->marketplace,
                        'account_type' => $campaign->adAccount?->account_type,
                    ],
                    'metrics' => $this->finalizeAccumulator($acc, $storeTotalSales, $organicSales, $scope->attributionWindow),
                    '_acc' => $acc,
                    '_store_ids' => $storeId > 0 ? [$storeId => true] : [],
                ];
            }

            return $items;
        }

        if ($level === 'ad_group') {
            $query = AdGroup::query()
                ->with(['campaign', 'adAccount.store'])
                ->whereIn('ad_account_id', $scope->accountIds);

            if ($scope->campaignRestricted && $scope->campaignIds !== []) {
                $query->whereIn('campaign_id', $scope->campaignIds);
            }
            if ($scope->adGroupIds !== []) {
                $query->whereIn('id', $scope->adGroupIds);
            }
            if ($scope->skuRestricted) {
                $allowedGroupIds = $this->resolveSkuAllowedAdGroupIds($scope);
                if ($allowedGroupIds === []) {
                    return [];
                }
                $query->whereIn('id', $allowedGroupIds);
            }

            if ($keyword !== null) {
                $term = '%'.$keyword.'%';
                $query->where(static function ($sub) use ($term): void {
                    $sub->where('name', 'like', $term)->orWhere('external_id', 'like', $term);
                });
            }

            /** @var Collection<int, AdGroup> $groups */
            $groups = $query->orderBy('id')->get();
            if ($groups->isEmpty()) {
                return [];
            }

            $groupIds = $groups->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $accByGroup = $scope->skuRestricted
                ? $this->aggregateSkuItemMetricsByParent($scope, 'ad_group_id', $groupIds)
                : $this->aggregateEntityMetricsByEntityId('ad_group', $groupIds, $scope);

            foreach ($groups as $group) {
                $id = (int) $group->id;
                $storeId = (int) ($group->adAccount?->store_id ?? 0);
                $storeIds = $storeId > 0 ? [$storeId] : [];
                [$storeTotalSales, $organicSales] = $this->sumStoreSalesForIds($storeIds, $storeSalesMap);
                $acc = $accByGroup[$id] ?? $this->emptyMetricAccumulator();

                $items[] = [
                    'dimension_key' => (string) $id,
                    'dimension_id' => $id,
                    'label' => $group->name,
                    'code' => $group->external_id,
                    'level' => 'ad_group',
                    'next_level' => $nextLevel,
                    'filter_param' => 'ad_group_id',
                    'filter_value' => $id,
                    'meta' => [
                        'ad_account_id' => (int) $group->ad_account_id,
                        'ad_account_name' => $group->adAccount?->name,
                        'campaign_id' => (int) $group->campaign_id,
                        'campaign_name' => $group->campaign?->name,
                        'status' => $group->status,
                        'default_bid' => (string) $group->default_bid,
                    ],
                    'metrics' => $this->finalizeAccumulator($acc, $storeTotalSales, $organicSales, $scope->attributionWindow),
                    '_acc' => $acc,
                    '_store_ids' => $storeId > 0 ? [$storeId => true] : [],
                ];
            }

            return $items;
        }

        if ($level === 'dss_line_item') {
            $query = DssLineItem::query()
                ->with(['adAccount.store', 'campaign', 'creative'])
                ->whereIn('ad_account_id', $scope->accountIds);

            if ($scope->campaignRestricted) {
                if ($scope->campaignIds === []) {
                    return [];
                }
                $query->whereIn('campaign_id', $scope->campaignIds);
            }

            if ($keyword !== null) {
                $term = '%'.$keyword.'%';
                $query->where(static function ($sub) use ($term): void {
                    $sub->where('name', 'like', $term)->orWhere('external_id', 'like', $term);
                });
            }

            /** @var Collection<int, DssLineItem> $lineItems */
            $lineItems = $query->orderBy('id')->get();
            if ($lineItems->isEmpty()) {
                return [];
            }

            $lineItemIds = $lineItems->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $accByLineItem = $this->aggregateEntityMetricsByEntityId('dss_line_item', $lineItemIds, $scope);

            foreach ($lineItems as $lineItem) {
                $id = (int) $lineItem->id;
                $storeId = (int) ($lineItem->adAccount?->store_id ?? 0);
                $storeIds = $storeId > 0 ? [$storeId] : [];
                [$storeTotalSales, $organicSales] = $this->sumStoreSalesForIds($storeIds, $storeSalesMap);
                $acc = $accByLineItem[$id] ?? $this->emptyMetricAccumulator();

                $items[] = [
                    'dimension_key' => (string) $id,
                    'dimension_id' => $id,
                    'label' => $lineItem->name,
                    'code' => $lineItem->external_id,
                    'level' => 'dss_line_item',
                    'next_level' => null,
                    'filter_param' => null,
                    'filter_value' => null,
                    'meta' => [
                        'ad_account_id' => (int) $lineItem->ad_account_id,
                        'ad_account_name' => $lineItem->adAccount?->name,
                        'campaign_id' => (int) $lineItem->campaign_id,
                        'campaign_name' => $lineItem->campaign?->name,
                        'creative_id' => $lineItem->creative_id !== null ? (int) $lineItem->creative_id : null,
                        'creative_name' => $lineItem->creative?->name,
                        'billing_model' => $lineItem->billing_model,
                        'cpm_bid' => (string) $lineItem->cpm_bid,
                        'budget' => (string) $lineItem->budget,
                        'status' => $lineItem->status,
                    ],
                    'metrics' => $this->finalizeAccumulator($acc, $storeTotalSales, $organicSales, $scope->attributionWindow),
                    '_acc' => $acc,
                    '_store_ids' => $storeId > 0 ? [$storeId => true] : [],
                ];
            }

            return $items;
        }

        // keyword level
        $query = AdKeyword::query()
            ->with(['campaign', 'adGroup', 'adAccount.store'])
            ->whereIn('ad_account_id', $scope->accountIds);

        if ($scope->campaignRestricted && $scope->campaignIds !== []) {
            $query->whereIn('campaign_id', $scope->campaignIds);
        }
        if ($scope->adGroupIds !== []) {
            $query->whereIn('ad_group_id', $scope->adGroupIds);
        }
        if ($scope->skuRestricted) {
            $allowedGroupIds = $this->resolveSkuAllowedAdGroupIds($scope);
            if ($allowedGroupIds === []) {
                return [];
            }
            $query->whereIn('ad_group_id', $allowedGroupIds);
        }

        if ($keyword !== null) {
            $term = '%'.$keyword.'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('keyword_text', 'like', $term)->orWhere('external_id', 'like', $term);
            });
        }

        /** @var Collection<int, AdKeyword> $keywords */
        $keywords = $query->orderBy('id')->get();
        if ($keywords->isEmpty()) {
            return [];
        }

        $keywordIds = $keywords->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $accByKeyword = $this->aggregateEntityMetricsByEntityId('keyword', $keywordIds, $scope);

        foreach ($keywords as $kw) {
            $id = (int) $kw->id;
            $storeId = (int) ($kw->adAccount?->store_id ?? 0);
            $storeIds = $storeId > 0 ? [$storeId] : [];
            [$storeTotalSales, $organicSales] = $this->sumStoreSalesForIds($storeIds, $storeSalesMap);
            $acc = $accByKeyword[$id] ?? $this->emptyMetricAccumulator();

            $items[] = [
                'dimension_key' => (string) $id,
                'dimension_id' => $id,
                'label' => $kw->keyword_text,
                'code' => $kw->external_id,
                'level' => 'keyword',
                'next_level' => null,
                'filter_param' => null,
                'filter_value' => null,
                'meta' => [
                    'ad_account_id' => (int) $kw->ad_account_id,
                    'ad_account_name' => $kw->adAccount?->name,
                    'campaign_id' => (int) $kw->campaign_id,
                    'campaign_name' => $kw->campaign?->name,
                    'ad_group_id' => (int) $kw->ad_group_id,
                    'ad_group_name' => $kw->adGroup?->name,
                    'match_type' => $kw->match_type,
                    'bid' => (string) $kw->bid,
                    'status' => $kw->status,
                ],
                'metrics' => $this->finalizeAccumulator($acc, $storeTotalSales, $organicSales, $scope->attributionWindow),
                '_acc' => $acc,
                '_store_ids' => $storeId > 0 ? [$storeId => true] : [],
            ];
        }

        return $items;
    }

    /**
     * @return array{
     *     dimension_key: string,
     *     dimension_id: ?int,
     *     label: string,
     *     code: ?string,
     *     filter_param: string,
     *     filter_value: int|string|null,
     *     meta: array<string, mixed>,
     * }
     */
    private function describeAccountDimension(AdAccount $account, string $level): array
    {
        return match ($level) {
            'platform' => [
                'dimension_key' => (string) $account->platform_id,
                'dimension_id' => (int) $account->platform_id,
                'label' => $account->platform?->name ?? 'Platform #'.$account->platform_id,
                'code' => $account->platform?->code,
                'filter_param' => 'platform_id',
                'filter_value' => (int) $account->platform_id,
                'meta' => [
                    'platform_code' => $account->platform?->code,
                    'accounts_count' => 0,
                ],
            ],
            'marketplace' => [
                'dimension_key' => strtoupper(trim((string) $account->marketplace)),
                'dimension_id' => null,
                'label' => strtoupper(trim((string) $account->marketplace)),
                'code' => strtoupper(trim((string) $account->marketplace)),
                'filter_param' => 'marketplace',
                'filter_value' => strtoupper(trim((string) $account->marketplace)),
                'meta' => [
                    'marketplace' => strtoupper(trim((string) $account->marketplace)),
                    'accounts_count' => 0,
                ],
            ],
            'store' => [
                'dimension_key' => (string) $account->store_id,
                'dimension_id' => (int) $account->store_id,
                'label' => $account->store?->name ?? 'Store #'.$account->store_id,
                'code' => $account->store?->code,
                'filter_param' => 'store_id',
                'filter_value' => (int) $account->store_id,
                'meta' => [
                    'marketplace' => $account->store?->marketplace ?? $account->marketplace,
                    'seller_type' => $account->store?->seller_type ?? $account->account_type,
                    'currency' => $account->store?->currency ?? $account->currency,
                    'accounts_count' => 0,
                ],
            ],
            'account_type' => [
                'dimension_key' => (string) $account->account_type,
                'dimension_id' => null,
                'label' => $account->account_type === '1p_supplier' ? '1P Supplier' : '3P Marketplace Seller',
                'code' => (string) $account->account_type,
                'filter_param' => 'account_type',
                'filter_value' => (string) $account->account_type,
                'meta' => [
                    'account_type' => (string) $account->account_type,
                    'accounts_count' => 0,
                ],
            ],
            'account' => [
                'dimension_key' => (string) $account->id,
                'dimension_id' => (int) $account->id,
                'label' => $account->name,
                'code' => $account->external_id,
                'filter_param' => 'ad_account_id',
                'filter_value' => (int) $account->id,
                'meta' => [
                    'external_id' => $account->external_id,
                    'account_type' => $account->account_type,
                    'marketplace' => $account->marketplace,
                    'store_id' => (int) $account->store_id,
                    'store_name' => $account->store?->name,
                    'brand' => $account->brand,
                    'product_line' => $account->product_line,
                    'owner_user_id' => $account->owner_user_id !== null ? (int) $account->owner_user_id : null,
                    'owner_name' => $account->owner?->name,
                    'currency' => $account->currency,
                ],
            ],
            'brand' => $this->describeNullableStringDimension(
                value: $account->brand,
                filterParam: 'brand',
                metaKey: 'brand',
            ),
            'product_line' => $this->describeNullableStringDimension(
                value: $account->product_line,
                filterParam: 'product_line',
                metaKey: 'product_line',
            ),
            'owner' => [
                'dimension_key' => (string) ($account->owner_user_id ?? 0),
                'dimension_id' => $account->owner_user_id !== null ? (int) $account->owner_user_id : null,
                'label' => $account->owner?->name ?? 'Unassigned',
                'code' => $account->owner?->email,
                'filter_param' => 'owner_user_id',
                'filter_value' => $account->owner_user_id !== null ? (int) $account->owner_user_id : null,
                'meta' => [
                    'owner_user_id' => $account->owner_user_id !== null ? (int) $account->owner_user_id : null,
                    'owner_name' => $account->owner?->name,
                    'accounts_count' => 0,
                ],
            ],
            default => [
                'dimension_key' => (string) $account->id,
                'dimension_id' => (int) $account->id,
                'label' => $account->name,
                'code' => $account->external_id,
                'filter_param' => 'ad_account_id',
                'filter_value' => (int) $account->id,
                'meta' => [],
            ],
        };
    }

    /**
     * @return array{
     *     dimension_key: string,
     *     dimension_id: ?int,
     *     label: string,
     *     code: ?string,
     *     filter_param: string,
     *     filter_value: string,
     *     meta: array<string, mixed>,
     * }
     */
    private function describeNullableStringDimension(?string $value, string $filterParam, string $metaKey): array
    {
        $trimmed = $value !== null ? trim($value) : '';
        $isAssigned = $trimmed !== '';

        return [
            'dimension_key' => $isAssigned ? $trimmed : '__unassigned__',
            'dimension_id' => null,
            'label' => $isAssigned ? $trimmed : 'Unassigned',
            'code' => $isAssigned ? $trimmed : null,
            'filter_param' => $filterParam,
            'filter_value' => $isAssigned ? $trimmed : '__unassigned__',
            'meta' => [
                $metaKey => $isAssigned ? $trimmed : null,
                'accounts_count' => 0,
            ],
        ];
    }

    /**
     * @param  list<int>  $entityIds
     * @return array<int, array<string, mixed>>
     */
    private function aggregateEntityMetricsByEntityId(
        string $entityType,
        array $entityIds,
        AnalyticsScopeContext $scope,
    ): array {
        if ($entityIds === []) {
            return [];
        }

        $fromStr = $scope->fromDate->format('Y-m-d');
        $toStr = $scope->toDate->format('Y-m-d');
        $window = $scope->attributionWindow;

        $rows = AdDailyMetric::query()
            ->select(['entity_id', 'currency'])
            ->selectRaw('SUM(impressions) AS impressions')
            ->selectRaw('SUM(clicks) AS clicks')
            ->selectRaw('SUM(spend) AS spend')
            ->selectRaw("SUM(advertised_sales_{$window}) AS advertised_sales")
            ->selectRaw("SUM(other_sales_{$window}) AS other_sales")
            ->selectRaw("SUM(orders_{$window}) AS orders")
            ->selectRaw("SUM(units_{$window}) AS units")
            ->where('entity_type', $entityType)
            ->whereIn('entity_id', $entityIds)
            ->whereIn('account_id', $scope->accountIds)
            ->whereBetween('metric_date', [$fromStr, $toStr])
            ->groupBy(['entity_id', 'currency'])
            ->get();

        $accumulators = [];
        foreach ($entityIds as $entityId) {
            $accumulators[$entityId] = $this->emptyMetricAccumulator();
        }

        foreach ($rows as $row) {
            $entityId = (int) $row->entity_id;
            if (! isset($accumulators[$entityId])) {
                continue;
            }

            $rowCurrency = strtoupper(trim((string) $row->currency));
            $spend6 = $this->currencyService->convertAmount((string) $row->spend, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
            $adv6 = $this->currencyService->convertAmount((string) $row->advertised_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
            $other6 = $this->currencyService->convertAmount((string) $row->other_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);

            $this->addToAccumulator(
                $accumulators[$entityId],
                (int) $row->impressions,
                (int) $row->clicks,
                (int) $row->orders,
                (int) $row->units,
                $spend6,
                $adv6,
                $other6,
            );
        }

        return $accumulators;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function aggregateRestrictedAccountMetrics(AnalyticsScopeContext $scope): array
    {
        if ($scope->metricEntityIds === [] || $scope->accountIds === []) {
            return [];
        }

        $fromStr = $scope->fromDate->format('Y-m-d');
        $toStr = $scope->toDate->format('Y-m-d');
        $window = $scope->attributionWindow;

        $rows = AdDailyMetric::query()
            ->select(['account_id', 'currency'])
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
            ->groupBy(['account_id', 'currency'])
            ->get();

        $accumulators = [];
        foreach ($scope->accountIds as $accountId) {
            $accumulators[$accountId] = $this->emptyMetricAccumulator();
        }

        foreach ($rows as $row) {
            $accountId = (int) $row->account_id;
            if (! isset($accumulators[$accountId])) {
                continue;
            }

            $rowCurrency = strtoupper(trim((string) $row->currency));
            $spend6 = $this->currencyService->convertAmount((string) $row->spend, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
            $adv6 = $this->currencyService->convertAmount((string) $row->advertised_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);
            $other6 = $this->currencyService->convertAmount((string) $row->other_sales, $rowCurrency, $scope->currency, $scope->tenantId, $toStr, 6);

            $this->addToAccumulator(
                $accumulators[$accountId],
                (int) $row->impressions,
                (int) $row->clicks,
                (int) $row->orders,
                (int) $row->units,
                $spend6,
                $adv6,
                $other6,
            );
        }

        return $accumulators;
    }

    /**
     * @return array<int, array{label: string, code: ?string, store_id: int, meta: array<string, mixed>}>
     */
    private function resolveQuadrantEntities(AnalyticsScopeContext $scope, string $entityType): array
    {
        $entities = [];

        if ($entityType === 'account') {
            foreach ($scope->accounts as $account) {
                $entities[(int) $account->id] = [
                    'label' => $account->name,
                    'code' => $account->external_id,
                    'store_id' => (int) $account->store_id,
                    'meta' => [
                        'account_type' => $account->account_type,
                        'marketplace' => $account->marketplace,
                        'brand' => $account->brand,
                    ],
                ];
            }

            return $entities;
        }

        if ($entityType === 'campaign') {
            $query = AdCampaign::query()
                ->with(['adAccount'])
                ->whereIn('ad_account_id', $scope->accountIds);
            if ($scope->campaignRestricted && $scope->campaignIds !== []) {
                $query->whereIn('id', $scope->campaignIds);
            }

            foreach ($query->orderBy('id')->get() as $campaign) {
                $entities[(int) $campaign->id] = [
                    'label' => $campaign->name,
                    'code' => $campaign->external_id,
                    'store_id' => (int) ($campaign->adAccount?->store_id ?? 0),
                    'meta' => [
                        'ad_account_id' => (int) $campaign->ad_account_id,
                        'ad_account_name' => $campaign->adAccount?->name,
                        'campaign_type' => $campaign->campaign_type,
                        'targeting_type' => $campaign->targeting_type,
                        'status' => $campaign->status,
                    ],
                ];
            }

            return $entities;
        }

        if ($entityType === 'ad_group') {
            $query = AdGroup::query()
                ->with(['campaign', 'adAccount'])
                ->whereIn('ad_account_id', $scope->accountIds);
            if ($scope->campaignRestricted && $scope->campaignIds !== []) {
                $query->whereIn('campaign_id', $scope->campaignIds);
            }
            if ($scope->adGroupIds !== []) {
                $query->whereIn('id', $scope->adGroupIds);
            }
            if ($scope->skuRestricted) {
                $allowedGroupIds = $this->resolveSkuAllowedAdGroupIds($scope);
                if ($allowedGroupIds === []) {
                    return [];
                }
                $query->whereIn('id', $allowedGroupIds);
            }

            foreach ($query->orderBy('id')->get() as $group) {
                $entities[(int) $group->id] = [
                    'label' => $group->name,
                    'code' => $group->external_id,
                    'store_id' => (int) ($group->adAccount?->store_id ?? 0),
                    'meta' => [
                        'ad_account_id' => (int) $group->ad_account_id,
                        'campaign_id' => (int) $group->campaign_id,
                        'campaign_name' => $group->campaign?->name,
                        'status' => $group->status,
                    ],
                ];
            }

            return $entities;
        }

        if ($entityType === 'item') {
            $query = AdItem::query()
                ->with(['campaign', 'adGroup', 'adAccount'])
                ->whereIn('ad_account_id', $scope->accountIds);
            if ($scope->campaignRestricted && $scope->campaignIds !== []) {
                $query->whereIn('campaign_id', $scope->campaignIds);
            }
            if ($scope->adGroupIds !== []) {
                $query->whereIn('ad_group_id', $scope->adGroupIds);
            }
            if ($scope->skuRestricted) {
                if ($scope->itemIds === []) {
                    return [];
                }
                $query->whereIn('id', $scope->itemIds);
            }

            foreach ($query->orderBy('id')->get() as $item) {
                $entities[(int) $item->id] = [
                    'label' => $item->title,
                    'code' => $item->sku,
                    'store_id' => (int) ($item->adAccount?->store_id ?? 0),
                    'meta' => [
                        'ad_account_id' => (int) $item->ad_account_id,
                        'campaign_id' => (int) $item->campaign_id,
                        'ad_group_id' => (int) $item->ad_group_id,
                        'item_id' => $item->item_id,
                        'sku' => $item->sku,
                        'status' => $item->status,
                    ],
                ];
            }

            return $entities;
        }

        if ($entityType === 'dss_line_item') {
            $query = DssLineItem::query()
                ->with(['campaign', 'adAccount', 'creative'])
                ->whereIn('ad_account_id', $scope->accountIds);
            if ($scope->campaignRestricted) {
                if ($scope->campaignIds === []) {
                    return [];
                }
                $query->whereIn('campaign_id', $scope->campaignIds);
            }

            foreach ($query->orderBy('id')->get() as $lineItem) {
                $entities[(int) $lineItem->id] = [
                    'label' => $lineItem->name,
                    'code' => $lineItem->external_id,
                    'store_id' => (int) ($lineItem->adAccount?->store_id ?? 0),
                    'meta' => [
                        'ad_account_id' => (int) $lineItem->ad_account_id,
                        'campaign_id' => (int) $lineItem->campaign_id,
                        'campaign_name' => $lineItem->campaign?->name,
                        'creative_id' => $lineItem->creative_id !== null ? (int) $lineItem->creative_id : null,
                        'creative_name' => $lineItem->creative?->name,
                        'billing_model' => $lineItem->billing_model,
                        'cpm_bid' => (string) $lineItem->cpm_bid,
                        'budget' => (string) $lineItem->budget,
                        'status' => $lineItem->status,
                    ],
                ];
            }

            return $entities;
        }

        // keyword
        $query = AdKeyword::query()
            ->with(['campaign', 'adGroup', 'adAccount'])
            ->whereIn('ad_account_id', $scope->accountIds);
        if ($scope->campaignRestricted && $scope->campaignIds !== []) {
            $query->whereIn('campaign_id', $scope->campaignIds);
        }
        if ($scope->adGroupIds !== []) {
            $query->whereIn('ad_group_id', $scope->adGroupIds);
        }
        if ($scope->skuRestricted) {
            $allowedGroupIds = $this->resolveSkuAllowedAdGroupIds($scope);
            if ($allowedGroupIds === []) {
                return [];
            }
            $query->whereIn('ad_group_id', $allowedGroupIds);
        }

        foreach ($query->orderBy('id')->get() as $kw) {
            $entities[(int) $kw->id] = [
                'label' => $kw->keyword_text,
                'code' => $kw->external_id,
                'store_id' => (int) ($kw->adAccount?->store_id ?? 0),
                'meta' => [
                    'ad_account_id' => (int) $kw->ad_account_id,
                    'campaign_id' => (int) $kw->campaign_id,
                    'ad_group_id' => (int) $kw->ad_group_id,
                    'match_type' => $kw->match_type,
                    'status' => $kw->status,
                ],
            ];
        }

        return $entities;
    }

    /**
     * @return list<int>
     */
    private function resolveSkuAllowedAdGroupIds(AnalyticsScopeContext $scope): array
    {
        if ($scope->itemIds === []) {
            return [];
        }

        return AdItem::query()
            ->whereIn('id', $scope->itemIds)
            ->pluck('ad_group_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $parentIds
     * @return array<int, array<string, mixed>>
     */
    private function aggregateSkuItemMetricsByParent(
        AnalyticsScopeContext $scope,
        string $parentColumn,
        array $parentIds,
    ): array {
        $accumulators = [];
        foreach ($parentIds as $parentId) {
            $accumulators[$parentId] = $this->emptyMetricAccumulator();
        }

        if ($scope->itemIds === [] || $parentIds === []) {
            return $accumulators;
        }

        $scopedItems = AdItem::query()
            ->select(['id', $parentColumn])
            ->whereIn('id', $scope->itemIds)
            ->whereIn($parentColumn, $parentIds)
            ->get();

        if ($scopedItems->isEmpty()) {
            return $accumulators;
        }

        $itemIds = $scopedItems->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $accByItem = $this->aggregateEntityMetricsByEntityId('item', $itemIds, $scope);

        foreach ($scopedItems as $item) {
            $parentId = (int) $item->getAttribute($parentColumn);
            $itemAcc = $accByItem[(int) $item->id] ?? null;
            if ($itemAcc !== null && isset($accumulators[$parentId])) {
                $this->addToAccumulator(
                    $accumulators[$parentId],
                    $itemAcc['impressions'],
                    $itemAcc['clicks'],
                    $itemAcc['orders'],
                    $itemAcc['units'],
                    $itemAcc['spend6'],
                    $itemAcc['adv6'],
                    $itemAcc['other6'],
                );
            }
        }

        return $accumulators;
    }

    /**
     * @param  list<array<string, mixed>>  $rawItems
     * @param  array<int, array{store_total_sales: string, organic_sales: string}>  $storeSalesMap
     * @return array<string, mixed>
     */
    private function computeDrilldownSummary(array $rawItems, array $storeSalesMap, string $window): array
    {
        $summaryAcc = $this->emptyMetricAccumulator();
        $storeIdSet = [];

        foreach ($rawItems as $item) {
            $acc = $item['_acc'];
            $this->addToAccumulator(
                $summaryAcc,
                $acc['impressions'],
                $acc['clicks'],
                $acc['orders'],
                $acc['units'],
                $acc['spend6'],
                $acc['adv6'],
                $acc['other6'],
            );

            foreach (array_keys($item['_store_ids']) as $storeId) {
                $storeIdSet[(int) $storeId] = true;
            }
        }

        [$storeTotalSales, $organicSales] = $this->sumStoreSalesForIds(array_keys($storeIdSet), $storeSalesMap);

        return $this->finalizeAccumulator($summaryAcc, $storeTotalSales, $organicSales, $window);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function sortDrilldownItems(array $items, string $sortBy, string $sortDir): array
    {
        $descending = strtolower(trim($sortDir)) !== 'asc';
        $field = strtolower(trim($sortBy));
        $isInt = in_array($field, AnalyticsMetricsService::INTEGER_METRICS, true);
        $isString = in_array($field, ['label', 'code'], true);

        usort($items, static function (array $left, array $right) use ($field, $descending, $isInt, $isString): int {
            if ($isString) {
                $leftStr = (string) ($left[$field] ?? '');
                $rightStr = (string) ($right[$field] ?? '');
                $cmp = strnatcasecmp($leftStr, $rightStr);
            } elseif ($field === 'spend_share' || $field === 'sales_share') {
                $cmp = bccomp((string) ($left[$field] ?? '0.00'), (string) ($right[$field] ?? '0.00'), 6);
            } elseif ($isInt) {
                $cmp = ((int) ($left['metrics'][$field] ?? 0)) <=> ((int) ($right['metrics'][$field] ?? 0));
            } else {
                $cmp = bccomp((string) ($left['metrics'][$field] ?? '0'), (string) ($right['metrics'][$field] ?? '0'), 6);
            }

            if ($cmp === 0) {
                return strnatcasecmp((string) $left['dimension_key'], (string) $right['dimension_key']);
            }

            return $descending ? -$cmp : $cmp;
        });

        return $items;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function buildPlacementRowPayload(
        array $metrics,
        string $totalSpend,
        string $totalSales,
        array $extra,
    ): array {
        $spendShare = $this->metricsService->computeShare((string) $metrics['spend'], $totalSpend);
        $salesShare = $this->metricsService->computeShare((string) $metrics['sales'], $totalSales);

        return [
            ...$extra,
            ...$metrics,
            'spend_share' => $spendShare,
            'sales_share' => $salesShare,
            'metrics' => $metrics,
        ];
    }

    private function resolveNextDrilldownLevel(string $level): ?string
    {
        if (in_array($level, ['keyword', 'dss_line_item'], true)) {
            return null;
        }

        $index = array_search($level, self::DRILLDOWN_LEVELS, true);
        if ($index === false || ! isset(self::DRILLDOWN_LEVELS[$index + 1])) {
            return null;
        }

        return self::DRILLDOWN_LEVELS[$index + 1];
    }

    /**
     * @param  list<string|null>  $candidates
     */
    private function matchesKeyword(string $needle, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate !== '' && mb_stripos($candidate, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $storeIds
     * @param  array<int, array{store_total_sales: string, organic_sales: string}>  $storeSalesMap
     * @return array{0: string, 1: string}
     */
    private function sumStoreSalesForIds(array $storeIds, array $storeSalesMap): array
    {
        $total6 = '0.000000';
        $organic6 = '0.000000';

        foreach (array_unique($storeIds) as $storeId) {
            $entry = $storeSalesMap[$storeId] ?? null;
            if ($entry === null) {
                continue;
            }

            $total6 = bcadd($total6, $entry['store_total_sales'], 6);
            $organic6 = bcadd($organic6, $entry['organic_sales'], 6);
        }

        return [
            $this->currencyService->roundMonetary($total6, 2),
            $this->currencyService->roundMonetary($organic6, 2),
        ];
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
     * }
     */
    private function emptyMetricAccumulator(): array
    {
        return [
            'impressions' => 0,
            'clicks' => 0,
            'orders' => 0,
            'units' => 0,
            'spend6' => '0.000000',
            'adv6' => '0.000000',
            'other6' => '0.000000',
        ];
    }

    /**
     * @param  array<string, mixed>  $acc
     */
    private function addToAccumulator(
        array &$acc,
        int $impressions,
        int $clicks,
        int $orders,
        int $units,
        string $spend6,
        string $adv6,
        string $other6,
    ): void {
        $acc['impressions'] += $impressions;
        $acc['clicks'] += $clicks;
        $acc['orders'] += $orders;
        $acc['units'] += $units;
        $acc['spend6'] = bcadd((string) $acc['spend6'], $spend6, 6);
        $acc['adv6'] = bcadd((string) $acc['adv6'], $adv6, 6);
        $acc['other6'] = bcadd((string) $acc['other6'], $other6, 6);
    }

    /**
     * @param  array<string, mixed>  $acc
     * @return array<string, mixed>
     */
    private function finalizeAccumulator(
        array $acc,
        string $storeTotalSales,
        string $organicSales,
        string $window,
    ): array {
        return $this->metricsService->finalizeMetrics(
            impressions: (int) $acc['impressions'],
            clicks: (int) $acc['clicks'],
            orders: (int) $acc['orders'],
            units: (int) $acc['units'],
            spend6: (string) $acc['spend6'],
            advSales6: (string) $acc['adv6'],
            otherSales6: (string) $acc['other6'],
            storeTotalSales: $storeTotalSales,
            organicSales: $organicSales,
            window: $window,
        );
    }
}
