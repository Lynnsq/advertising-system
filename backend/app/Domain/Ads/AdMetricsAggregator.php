<?php

declare(strict_types=1);

namespace App\Domain\Ads;

use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdDailyMetric;
use App\Models\Scopes\TenantScope;
use App\Models\StoreDailySale;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class AdMetricsAggregator
{
    /**
     * @var list<string>
     */
    private const SUPPORTED_ENTITY_TYPES = ['account', 'campaign', 'ad_group', 'item', 'keyword', 'dss_line_item'];

    /**
     * @var list<string>
     */
    private const SUPPORTED_WINDOWS = ['3d', '14d', '30d'];

    /**
     * @var list<string>
     */
    private const DECIMAL_SORT_METRICS = [
        'spend',
        'advertised_sales',
        'other_sales',
        'sales',
        'roas',
        'acos',
        'tacos',
        'ctr',
        'cpc',
        'cpm',
        'cvr',
    ];

    /**
     * @var list<string>
     */
    private const INTEGER_SORT_METRICS = [
        'impressions',
        'clicks',
        'orders',
        'units',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly CurrencyConverter $currencyConverter,
        private readonly AdRequestContext $requestContext,
    ) {}

    public function isMetricSortField(?string $field): bool
    {
        if (! is_string($field) || trim($field) === '') {
            return false;
        }

        $normalized = strtolower(trim($field));

        return in_array($normalized, self::DECIMAL_SORT_METRICS, true)
            || in_array($normalized, self::INTEGER_SORT_METRICS, true);
    }

    /**
     * @param  list<int>  $entityIds
     * @param  array<int, int>|null  $entityAccountMap  Map of entity_id => ad_account_id
     * @return array<int, array<string, mixed>>
     */
    public function aggregateForEntities(
        string $entityType,
        array $entityIds,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        string $window = '14d',
        ?string $displayCurrency = null,
        ?array $entityAccountMap = null,
    ): array {
        $normalizedEntityType = strtolower(trim($entityType));
        if (! in_array($normalizedEntityType, self::SUPPORTED_ENTITY_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported entity type for metrics aggregation: {$entityType}");
        }

        $normalizedWindow = strtolower(trim($window));
        if (! in_array($normalizedWindow, self::SUPPORTED_WINDOWS, true)) {
            throw new InvalidArgumentException("Unsupported attribution window: {$window}");
        }

        $uniqueIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $entityIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($uniqueIds === []) {
            return [];
        }

        $tenantId = $this->tenantContext->tenantId();
        $targetCurrency = strtoupper(trim($displayCurrency ?? $this->tenantContext->tenant()?->default_currency ?? 'USD'));
        [$resolvedFrom, $resolvedTo] = $this->requestContext->resolveDateRange(
            $dateFrom,
            $dateTo,
            'ad_daily_metrics',
            $normalizedEntityType,
        );

        $resolvedEntityAccountMap = $entityAccountMap ?? $this->resolveEntityAccountMap($normalizedEntityType, $uniqueIds);
        $accountIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, array_values($resolvedEntityAccountMap)),
            static fn (int $id): bool => $id > 0,
        )));

        $query = AdDailyMetric::query()
            ->select(['account_id', 'entity_id', 'currency'])
            ->selectRaw('SUM(impressions) AS impressions')
            ->selectRaw('SUM(clicks) AS clicks')
            ->selectRaw('SUM(spend) AS spend')
            ->selectRaw("SUM(advertised_sales_{$normalizedWindow}) AS advertised_sales")
            ->selectRaw("SUM(other_sales_{$normalizedWindow}) AS other_sales")
            ->selectRaw("SUM(orders_{$normalizedWindow}) AS orders")
            ->selectRaw("SUM(units_{$normalizedWindow}) AS units")
            ->whereBetween('metric_date', [$resolvedFrom, $resolvedTo])
            ->where('entity_type', $normalizedEntityType)
            ->whereIn('entity_id', $uniqueIds)
            ->groupBy(['account_id', 'entity_id', 'currency']);

        if ($accountIds !== []) {
            $query->whereIn('account_id', $accountIds);
        }

        $rows = $query->get();

        /** @var array<int, array{impressions: int, clicks: int, orders: int, units: int, spend: string, advertised_sales: string, other_sales: string}> $buckets */
        $buckets = [];
        foreach ($uniqueIds as $id) {
            $buckets[$id] = [
                'impressions' => 0,
                'clicks' => 0,
                'orders' => 0,
                'units' => 0,
                'spend' => '0.00',
                'advertised_sales' => '0.00',
                'other_sales' => '0.00',
            ];
        }

        foreach ($rows as $row) {
            $entityId = (int) $row->entity_id;
            $accountId = (int) $row->account_id;
            if (! isset($resolvedEntityAccountMap[$entityId]) && $accountId > 0) {
                $resolvedEntityAccountMap[$entityId] = $accountId;
                $accountIds[] = $accountId;
            }

            $rowCurrency = strtoupper(trim((string) $row->currency));
            $convertedSpend = $this->convertCurrencyAmount(
                (string) $row->spend,
                $rowCurrency,
                $targetCurrency,
                $tenantId,
                $resolvedTo,
                2,
            );
            $convertedAdvSales = $this->convertCurrencyAmount(
                (string) $row->advertised_sales,
                $rowCurrency,
                $targetCurrency,
                $tenantId,
                $resolvedTo,
                2,
            );
            $convertedOtherSales = $this->convertCurrencyAmount(
                (string) $row->other_sales,
                $rowCurrency,
                $targetCurrency,
                $tenantId,
                $resolvedTo,
                2,
            );

            $buckets[$entityId]['impressions'] += (int) $row->impressions;
            $buckets[$entityId]['clicks'] += (int) $row->clicks;
            $buckets[$entityId]['orders'] += (int) $row->orders;
            $buckets[$entityId]['units'] += (int) $row->units;
            $buckets[$entityId]['spend'] = bcadd($buckets[$entityId]['spend'], $convertedSpend, 2);
            $buckets[$entityId]['advertised_sales'] = bcadd($buckets[$entityId]['advertised_sales'], $convertedAdvSales, 2);
            $buckets[$entityId]['other_sales'] = bcadd($buckets[$entityId]['other_sales'], $convertedOtherSales, 2);
        }

        $accountIds = array_values(array_unique(array_filter($accountIds, static fn (int $id): bool => $id > 0)));
        [$accountToStore, $storeTotalSales] = $this->aggregateStoreTotalSales(
            $accountIds,
            $resolvedFrom,
            $resolvedTo,
            $targetCurrency,
            $tenantId,
        );

        $results = [];
        foreach ($uniqueIds as $entityId) {
            $accountId = $resolvedEntityAccountMap[$entityId] ?? null;
            $storeId = $accountId !== null ? ($accountToStore[$accountId] ?? null) : null;
            $storeSales = $storeId !== null ? ($storeTotalSales[$storeId] ?? null) : null;

            $computed = $this->metricsCalculator->computeWindowMetrics(
                $buckets[$entityId],
                $normalizedWindow,
                $storeSales,
            );

            $results[$entityId] = [
                ...$computed,
                'currency' => $targetCurrency,
                'window' => $normalizedWindow,
                'store_total_sales' => $storeSales,
            ];
        }

        return $results;
    }

    /**
     * @param  list<int>  $entityIds
     * @param  array<int, array<string, mixed>>  $metricsById
     * @return list<int>
     */
    public function sortEntityIdsByMetric(
        array $entityIds,
        array $metricsById,
        string $sortBy,
        string $sortDir = 'desc',
    ): array {
        $field = strtolower(trim($sortBy));
        $descending = strtolower(trim($sortDir)) !== 'asc';
        $isDecimal = in_array($field, self::DECIMAL_SORT_METRICS, true);

        $sorted = array_values($entityIds);
        usort($sorted, static function (int $leftId, int $rightId) use ($metricsById, $field, $descending, $isDecimal): int {
            $leftVal = $metricsById[$leftId][$field] ?? ($isDecimal ? '0' : 0);
            $rightVal = $metricsById[$rightId][$field] ?? ($isDecimal ? '0' : 0);

            $cmp = $isDecimal
                ? bccomp((string) $leftVal, (string) $rightVal, 4)
                : ((int) $leftVal <=> (int) $rightVal);

            if ($cmp === 0) {
                return $leftId <=> $rightId;
            }

            return $descending ? -$cmp : $cmp;
        });

        return $sorted;
    }

    /**
     * @param  list<int>  $entityIds
     * @return array<int, int>
     */
    private function resolveEntityAccountMap(string $entityType, array $entityIds): array
    {
        [$table, $accountCol] = match ($entityType) {
            'account' => ['ad_accounts', 'id'],
            'campaign' => ['ad_campaigns', 'ad_account_id'],
            'ad_group' => ['ad_groups', 'ad_account_id'],
            'item' => ['ad_items', 'ad_account_id'],
            'keyword' => ['ad_keywords', 'ad_account_id'],
            'dss_line_item' => ['dss_line_items', 'ad_account_id'],
        };

        $query = DB::table($table)
            ->select(['id', "{$accountCol} as account_id"])
            ->whereIn('id', $entityIds);

        $tenantId = $this->tenantContext->tenantId();
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $map = [];
        foreach ($query->get() as $row) {
            $map[(int) $row->id] = (int) $row->account_id;
        }

        return $map;
    }

    /**
     * @param  list<int>  $accountIds
     * @return array{0: array<int, int>, 1: array<int, string>}
     */
    private function aggregateStoreTotalSales(
        array $accountIds,
        string $dateFrom,
        string $dateTo,
        string $targetCurrency,
        ?int $tenantId,
    ): array {
        if ($accountIds === []) {
            return [[], []];
        }

        $accountToStore = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdAccount::withoutGlobalScope(TenantScope::class)
                ->whereIn('id', $accountIds)
                ->pluck('store_id', 'id')
                ->map(static fn (mixed $storeId): int => (int) $storeId)
                ->all(),
        );

        $storeIds = array_values(array_unique(array_filter(
            array_values($accountToStore),
            static fn (int $storeId): bool => $storeId > 0,
        )));

        if ($storeIds === []) {
            return [$accountToStore, []];
        }

        $salesRows = $this->dataScopeResolver->withoutAdDataScope(
            static fn () => StoreDailySale::query()
                ->select(['store_id', 'currency'])
                ->selectRaw('SUM(total_sales) AS total_sales')
                ->whereIn('store_id', $storeIds)
                ->whereBetween('metric_date', [$dateFrom, $dateTo])
                ->groupBy(['store_id', 'currency'])
                ->get(),
        );

        /** @var array<int, string> $storeTotals */
        $storeTotals = [];
        foreach ($salesRows as $row) {
            $storeId = (int) $row->store_id;
            $rowCurrency = strtoupper(trim((string) $row->currency));
            $converted = $this->convertCurrencyAmount(
                (string) $row->total_sales,
                $rowCurrency,
                $targetCurrency,
                $tenantId,
                $dateTo,
                2,
            );

            $storeTotals[$storeId] = isset($storeTotals[$storeId])
                ? bcadd($storeTotals[$storeId], $converted, 2)
                : $converted;
        }

        return [$accountToStore, $storeTotals];
    }

    private function convertCurrencyAmount(
        string $amount,
        string $fromCurrency,
        string $toCurrency,
        ?int $tenantId,
        string $asOfDate,
        int $scale,
    ): string {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === $to) {
            return $this->metricsCalculator->normalizeDecimal($amount, $scale);
        }

        foreach ([$asOfDate, null, '2099-12-31'] as $candidateDate) {
            try {
                return $this->currencyConverter->convert($amount, $from, $to, $tenantId, $candidateDate, $scale);
            } catch (RuntimeException) {
                // Fall back to latest available rate or USD pivot
            }
        }

        if ($from !== 'USD' && $to !== 'USD') {
            $usdAmount = $this->convertCurrencyAmount($amount, $from, 'USD', $tenantId, $asOfDate, $scale + 4);

            return $this->convertCurrencyAmount($usdAmount, 'USD', $to, $tenantId, $asOfDate, $scale);
        }

        throw new RuntimeException(sprintf('Exchange rate not found for %s -> %s.', $from, $to));
    }
}
