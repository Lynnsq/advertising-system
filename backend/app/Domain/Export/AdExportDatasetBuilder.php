<?php

declare(strict_types=1);

namespace App\Domain\Export;

use App\Domain\AdPlatform\RetailReadinessEvaluator;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\ResolvedDataScope;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\CatalogProduct;
use App\Models\DssLineItem;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class AdExportDatasetBuilder
{
    /**
     * @var list<string>
     */
    public const array SUPPORTED_DATASETS = [
        'campaigns',
        'ad_groups',
        'items',
        'keywords',
        'negative_keywords',
        'search_terms',
        'catalog_products',
        'dss_line_items',
    ];

    /**
     * @var list<string>
     */
    private const array SUPPORTED_WINDOWS = ['3d', '14d', '30d'];

    private const int CHUNK_SIZE = 200;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly CurrencyConverter $currencyConverter,
        private readonly RetailReadinessEvaluator $readinessEvaluator,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function countRows(User $user, string $dataset, array $filters): int
    {
        $normalizedDataset = $this->assertDataset($dataset);
        $tenantId = $this->resolveTenantIdForUser($user);

        if ($tenantId === null) {
            return 0;
        }

        $window = $this->normalizeWindow(is_string($filters['attribution_window'] ?? null) ? $filters['attribution_window'] : null);
        $displayCurrency = $this->normalizeCurrency(
            is_string($filters['display_currency'] ?? null) ? $filters['display_currency'] : null,
            $tenantId,
        );

        return $this->tenantContext->runInTenant($tenantId, function () use ($user, $tenantId, $normalizedDataset, $filters, $window, $displayCurrency): int {
            return $this->dataScopeResolver->withoutAdDataScope(function () use ($user, $tenantId, $normalizedDataset, $filters, $window, $displayCurrency): int {
                $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);

                if ($normalizedDataset === 'search_terms') {
                    return $this->countSearchTerms($tenantId, $scope, $filters, $window, $displayCurrency);
                }

                $query = $this->buildEntityQuery($normalizedDataset, $tenantId, $scope, $filters);

                return $query->count();
            });
        });
    }

    /**
     * @return list<string>
     */
    public function headers(string $dataset, string $window, string $displayCurrency): array
    {
        $normalizedDataset = $this->assertDataset($dataset);
        $this->normalizeWindow($window);
        $this->normalizeCurrency($displayCurrency);

        $metricHeaders = [
            'Attribution Window',
            'Display Currency',
            'Impressions',
            'Clicks',
            'Spend',
            'Advertised SKU Sales',
            'Other SKU Sales',
            'Total Sales',
            'Orders',
            'Units',
            'ROAS',
            'ACOS',
            'CTR',
            'CPC',
            'CPM',
            'CVR',
        ];

        return match ($normalizedDataset) {
            'campaigns' => [
                'ID',
                'External ID',
                'Campaign Name',
                'Ad Account',
                'Store',
                'Marketplace',
                'Account Type',
                'Brand',
                'Campaign Type',
                'Targeting Type',
                'Status',
                'Sync State',
                'Account Currency',
                'Daily Budget',
                'Total Budget',
                'Budget Rollover',
                'Start Date',
                'End Date',
                ...$metricHeaders,
            ],
            'ad_groups' => [
                'ID',
                'External ID',
                'Ad Group Name',
                'Campaign',
                'Campaign Type',
                'Targeting Type',
                'Ad Account',
                'Store',
                'Marketplace',
                'Status',
                'Sync State',
                'Account Currency',
                'Default Bid',
                ...$metricHeaders,
            ],
            'items' => [
                'ID',
                'External ID',
                'Item ID',
                'SKU',
                'Product Title',
                'Campaign',
                'Ad Group',
                'Ad Account',
                'Marketplace',
                'Status',
                'Paused By Guard',
                'Sync State',
                'Account Currency',
                'Bid',
                'Retail Readiness',
                ...$metricHeaders,
            ],
            'keywords' => [
                'ID',
                'External ID',
                'Keyword',
                'Match Type',
                'Campaign',
                'Ad Group',
                'Ad Account',
                'Marketplace',
                'Status',
                'Sync State',
                'Account Currency',
                'Bid',
                ...$metricHeaders,
            ],
            'negative_keywords' => [
                'ID',
                'External ID',
                'Negative Keyword',
                'Match Type',
                'Scope Level',
                'Campaign',
                'Ad Group',
                'Ad Account',
                'Marketplace',
                'Status',
                'Sync State',
                'Created At',
            ],
            'search_terms' => [
                'Search Term',
                'Source Type',
                'Source Keyword',
                'Harvested Status',
                'Campaign',
                'Ad Group',
                'Ad Account',
                'Marketplace',
                'Source Currency',
                'Attribution Window',
                'Display Currency',
                'Impressions',
                'Clicks',
                'Spend',
                'Advertised SKU Sales',
                'Other SKU Sales',
                'Total Sales',
                'Orders',
                'ROAS',
                'ACOS',
                'CTR',
                'CPC',
                'CVR',
            ],
            'catalog_products' => [
                'ID',
                'Item ID',
                'SKU',
                'Product Title',
                'Store',
                'Marketplace',
                'Brand',
                'Product Line',
                'Category',
                'Store Currency',
                'Price',
                'Buy Box Price',
                'Display Currency',
                'Price (Display)',
                'Inventory Qty',
                'Stock Status',
                'Has Buy Box',
                'Organic Rank',
                'Category Match',
                'Rating',
                'Review Count',
                'Listing Score',
                'Retail Readiness',
                'Search In-grid Eligible',
                'Auto Pause On Stockout',
                'Last Checked At',
            ],
            'dss_line_items' => [
                'ID',
                'External ID',
                'Line Item Name',
                'Campaign',
                'Ad Account',
                'Store',
                'Marketplace',
                'Creative',
                'Billing Model',
                'CPM Bid',
                'Budget',
                'Audience Segments',
                'Placement Slots',
                'Status',
                'Sync State',
                'Account Currency',
                ...$metricHeaders,
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Generator<int, list<scalar|null>>
     */
    public function iterateRows(
        User $user,
        string $dataset,
        array $filters,
        string $window,
        string $displayCurrency,
    ): Generator {
        $normalizedDataset = $this->assertDataset($dataset);
        $normalizedWindow = $this->normalizeWindow($window);
        $tenantId = $this->resolveTenantIdForUser($user);

        if ($tenantId === null) {
            return;
        }

        $normalizedCurrency = $this->normalizeCurrency($displayCurrency, $tenantId);

        if ($normalizedDataset === 'search_terms') {
            yield from $this->iterateSearchTermRows($user, $tenantId, $filters, $normalizedWindow, $normalizedCurrency);

            return;
        }

        yield from $this->iterateEntityRows($user, $tenantId, $normalizedDataset, $filters, $normalizedWindow, $normalizedCurrency);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Generator<int, list<scalar|null>>
     */
    private function iterateEntityRows(
        User $user,
        int $tenantId,
        string $dataset,
        array $filters,
        string $window,
        string $displayCurrency,
    ): Generator {
        [$dateFrom, $dateTo] = $this->tenantContext->runInTenant(
            $tenantId,
            fn (): array => $this->resolveDateRange($tenantId, $filters, $dataset),
        );

        $windowLabel = strtoupper($window);
        $asOfDate = $dateTo;
        $lastId = 0;

        while (true) {
            /** @var list<list<scalar|null>> $batchRows */
            $batchRows = $this->tenantContext->runInTenant($tenantId, function () use (
                $user,
                $tenantId,
                $dataset,
                $filters,
                $window,
                $windowLabel,
                $displayCurrency,
                $dateFrom,
                $dateTo,
                $asOfDate,
                &$lastId,
            ): array {
                return $this->dataScopeResolver->withoutAdDataScope(function () use (
                    $user,
                    $tenantId,
                    $dataset,
                    $filters,
                    $window,
                    $windowLabel,
                    $displayCurrency,
                    $dateFrom,
                    $dateTo,
                    $asOfDate,
                    &$lastId,
                ): array {
                    $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
                    $query = $this->buildEntityQuery($dataset, $tenantId, $scope, $filters);

                    $with = match ($dataset) {
                        'campaigns' => ['adAccount.store'],
                        'ad_groups' => ['adAccount.store', 'campaign'],
                        'items' => ['adAccount', 'campaign', 'adGroup', 'catalogProduct'],
                        'keywords', 'negative_keywords' => ['adAccount', 'campaign', 'adGroup'],
                        'catalog_products' => ['store'],
                        'dss_line_items' => ['adAccount.store', 'campaign', 'creative'],
                        default => [],
                    };

                    if ($with !== []) {
                        $query->with($with);
                    }

                    /** @var Collection<int, AdCampaign|AdGroup|AdItem|AdKeyword|AdNegativeKeyword|CatalogProduct|DssLineItem> $chunk */
                    $chunk = $query
                        ->where('id', '>', $lastId)
                        ->orderBy('id')
                        ->limit(self::CHUNK_SIZE)
                        ->get();

                    if ($chunk->isEmpty()) {
                        return [];
                    }

                    $lastItem = $chunk->last();
                    $lastId = (int) $lastItem->getKey();

                    $metricsByEntity = [];
                    $metricEntityType = $this->metricEntityTypeForDataset($dataset);

                    if ($metricEntityType !== null) {
                        $entityIds = [];
                        $accountIds = [];

                        foreach ($chunk as $record) {
                            $entityIds[] = (int) $record->getKey();
                            $accountId = (int) $record->getAttribute('ad_account_id');
                            if ($accountId > 0) {
                                $accountIds[$accountId] = $accountId;
                            }
                        }

                        $metricsByEntity = $this->aggregateDailyMetricsForChunk(
                            tenantId: $tenantId,
                            entityType: $metricEntityType,
                            entityIds: $entityIds,
                            accountIds: array_values($accountIds),
                            dateFrom: $dateFrom,
                            dateTo: $dateTo,
                            window: $window,
                            displayCurrency: $displayCurrency,
                        );
                    }

                    $rows = [];
                    foreach ($chunk as $record) {
                        $entityId = (int) $record->getKey();
                        $computed = $metricsByEntity[$entityId]
                            ?? $this->metricsCalculator->computeWindowMetrics([], $window);

                        $rows[] = match ($dataset) {
                            'campaigns' => $this->mapCampaignRow($record, $windowLabel, $displayCurrency, $computed),
                            'ad_groups' => $this->mapAdGroupRow($record, $windowLabel, $displayCurrency, $computed),
                            'items' => $this->mapAdItemRow($record, $windowLabel, $displayCurrency, $computed),
                            'keywords' => $this->mapKeywordRow($record, $windowLabel, $displayCurrency, $computed),
                            'negative_keywords' => $this->mapNegativeKeywordRow($record),
                            'catalog_products' => $this->mapCatalogProductRow($record, $tenantId, $displayCurrency, $asOfDate),
                            'dss_line_items' => $this->mapDssLineItemRow($record, $windowLabel, $displayCurrency, $computed),
                        };
                    }

                    return $rows;
                });
            });

            if ($batchRows === []) {
                break;
            }

            foreach ($batchRows as $row) {
                yield $row;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Generator<int, list<scalar|null>>
     */
    private function iterateSearchTermRows(
        User $user,
        int $tenantId,
        array $filters,
        string $window,
        string $displayCurrency,
    ): Generator {
        [$dateFrom, $dateTo] = $this->tenantContext->runInTenant(
            $tenantId,
            fn (): array => $this->resolveDateRange($tenantId, $filters, 'search_terms'),
        );

        $windowLabel = strtoupper($window);
        $minSpend = $this->parseNullableDecimalFilter($filters['min_spend'] ?? null, 2);
        $offset = 0;

        while (true) {
            /** @var array{fetched_count: int, rows: list<list<scalar|null>>} $batch */
            $batch = $this->tenantContext->runInTenant($tenantId, function () use (
                $user,
                $tenantId,
                $filters,
                $window,
                $windowLabel,
                $displayCurrency,
                $dateFrom,
                $dateTo,
                $minSpend,
                $offset,
            ): array {
                return $this->dataScopeResolver->withoutAdDataScope(function () use (
                    $user,
                    $tenantId,
                    $filters,
                    $window,
                    $windowLabel,
                    $displayCurrency,
                    $dateFrom,
                    $dateTo,
                    $minSpend,
                    $offset,
                ): array {
                    $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
                    $query = $this->buildSearchTermGroupedQuery($tenantId, $scope, $filters, $window, $dateFrom, $dateTo);

                    $rawChunk = $query
                        ->orderBy('stm.account_id')
                        ->orderBy('stm.campaign_id')
                        ->orderBy('stm.ad_group_id')
                        ->orderBy('stm.search_term')
                        ->orderBy('stm.source_type')
                        ->orderBy('stm.source_keyword_id')
                        ->orderBy('stm.harvested_status')
                        ->orderBy('stm.currency')
                        ->offset($offset)
                        ->limit(self::CHUNK_SIZE)
                        ->get();

                    $fetchedCount = $rawChunk->count();
                    if ($fetchedCount === 0) {
                        return ['fetched_count' => 0, 'rows' => []];
                    }

                    $keywordIds = $rawChunk
                        ->pluck('source_keyword_id')
                        ->filter(static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->unique()
                        ->values()
                        ->all();

                    /** @var array<int, string> $keywordTexts */
                    $keywordTexts = $keywordIds !== []
                        ? AdKeyword::withTrashed()
                            ->whereIn('id', $keywordIds)
                            ->pluck('keyword_text', 'id')
                            ->all()
                        : [];

                    $rows = [];
                    foreach ($rawChunk as $entry) {
                        $sourceCurrency = strtoupper(trim((string) ($entry->currency ?? 'USD')));
                        $convertedSpend = $this->convertCurrencyAmount(
                            $this->metricsCalculator->normalizeDecimal((string) ($entry->spend ?? '0'), 2),
                            $sourceCurrency,
                            $displayCurrency,
                            $tenantId,
                            $dateTo,
                            2,
                        );

                        if ($minSpend !== null && bccomp($convertedSpend, $minSpend, 2) < 0) {
                            continue;
                        }

                        $convertedSales = $this->convertCurrencyAmount(
                            $this->metricsCalculator->normalizeDecimal((string) ($entry->sales ?? '0'), 2),
                            $sourceCurrency,
                            $displayCurrency,
                            $tenantId,
                            $dateTo,
                            2,
                        );

                        $computed = $this->metricsCalculator->computeWindowMetrics([
                            'impressions' => (int) ($entry->impressions ?? 0),
                            'clicks' => (int) ($entry->clicks ?? 0),
                            'spend' => $convertedSpend,
                            "sales_{$window}" => $convertedSales,
                            "orders_{$window}" => (int) ($entry->orders ?? 0),
                        ], $window);

                        $sourceKeywordId = $entry->source_keyword_id !== null ? (int) $entry->source_keyword_id : null;
                        $sourceKeywordText = $sourceKeywordId !== null ? ($keywordTexts[$sourceKeywordId] ?? null) : null;

                        $rows[] = [
                            (string) $entry->search_term,
                            (string) $entry->source_type,
                            $sourceKeywordText,
                            (string) $entry->harvested_status,
                            (string) ($entry->campaign_name ?? ''),
                            (string) ($entry->ad_group_name ?? ''),
                            (string) ($entry->ad_account_name ?? ''),
                            (string) ($entry->marketplace ?? ''),
                            $sourceCurrency,
                            $windowLabel,
                            $displayCurrency,
                            $computed['impressions'],
                            $computed['clicks'],
                            $computed['spend'],
                            $computed['advertised_sales'],
                            $computed['other_sales'],
                            $computed['sales'],
                            $computed['orders'],
                            $computed['roas'],
                            $computed['acos'],
                            $computed['ctr'],
                            $computed['cpc'],
                            $computed['cvr'],
                        ];
                    }

                    return ['fetched_count' => $fetchedCount, 'rows' => $rows];
                });
            });

            if ($batch['fetched_count'] === 0) {
                break;
            }

            foreach ($batch['rows'] as $row) {
                yield $row;
            }

            if ($batch['fetched_count'] < self::CHUNK_SIZE) {
                break;
            }

            $offset += $batch['fetched_count'];
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function countSearchTerms(
        int $tenantId,
        ResolvedDataScope $scope,
        array $filters,
        string $window,
        string $displayCurrency,
    ): int {
        [$dateFrom, $dateTo] = $this->resolveDateRange($tenantId, $filters, 'search_terms');
        $minSpend = $this->parseNullableDecimalFilter($filters['min_spend'] ?? null, 2);
        $groupedQuery = $this->buildSearchTermGroupedQuery($tenantId, $scope, $filters, $window, $dateFrom, $dateTo);

        if ($minSpend === null) {
            return DB::query()->fromSub($groupedQuery, 'st_groups')->count();
        }

        $count = 0;
        $offset = 0;

        while (true) {
            $chunk = (clone $groupedQuery)
                ->orderBy('stm.account_id')
                ->orderBy('stm.campaign_id')
                ->orderBy('stm.ad_group_id')
                ->orderBy('stm.search_term')
                ->orderBy('stm.source_type')
                ->orderBy('stm.source_keyword_id')
                ->orderBy('stm.harvested_status')
                ->orderBy('stm.currency')
                ->offset($offset)
                ->limit(self::CHUNK_SIZE)
                ->get();

            if ($chunk->isEmpty()) {
                break;
            }

            foreach ($chunk as $entry) {
                $sourceCurrency = strtoupper(trim((string) ($entry->currency ?? 'USD')));
                $convertedSpend = $this->convertCurrencyAmount(
                    $this->metricsCalculator->normalizeDecimal((string) ($entry->spend ?? '0'), 2),
                    $sourceCurrency,
                    $displayCurrency,
                    $tenantId,
                    $dateTo,
                    2,
                );

                if (bccomp($convertedSpend, $minSpend, 2) >= 0) {
                    $count++;
                }
            }

            if ($chunk->count() < self::CHUNK_SIZE) {
                break;
            }

            $offset += $chunk->count();
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<AdCampaign|AdGroup|AdItem|AdKeyword|AdNegativeKeyword|CatalogProduct|DssLineItem>
     */
    private function buildEntityQuery(
        string $dataset,
        int $tenantId,
        ResolvedDataScope $scope,
        array $filters,
    ): Builder {
        /** @var Builder<AdCampaign|AdGroup|AdItem|AdKeyword|AdNegativeKeyword|CatalogProduct|DssLineItem> $query */
        $query = match ($dataset) {
            'campaigns' => AdCampaign::query(),
            'ad_groups' => AdGroup::query(),
            'items' => AdItem::query(),
            'keywords' => AdKeyword::query(),
            'negative_keywords' => AdNegativeKeyword::query(),
            'catalog_products' => CatalogProduct::query(),
            'dss_line_items' => DssLineItem::query(),
        };

        $this->applyResolvedDataScope($query, $dataset, $tenantId, $scope);

        if ($dataset === 'catalog_products') {
            $this->applyCatalogFilters($query, $filters);

            return $query;
        }

        $this->applyAdEntityFilters($query, $dataset, $filters);

        return $query;
    }

    /**
     * @param  Builder<AdCampaign|AdGroup|AdItem|AdKeyword|AdNegativeKeyword|CatalogProduct|DssLineItem>  $query
     */
    private function applyResolvedDataScope(
        Builder $query,
        string $dataset,
        int $tenantId,
        ResolvedDataScope $scope,
    ): void {
        if ($scope->isAll()) {
            return;
        }

        if (
            $scope->platformIds === []
            && $scope->storeIds === []
            && $scope->adAccountIds === []
            && $scope->skuList === []
            && $scope->campaignIds === []
        ) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($dataset === 'catalog_products') {
            if ($scope->storeIds !== []) {
                $query->whereIn('store_id', $scope->storeIds);
            }

            if ($scope->platformIds !== []) {
                $query->whereIn('store_id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                    $sub->select('id')
                        ->from('stores')
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('platform_id', $scope->platformIds);
                });
            }

            if ($scope->adAccountIds !== []) {
                $query->whereIn('store_id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                    $sub->select('store_id')
                        ->from('ad_accounts')
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('id', $scope->adAccountIds);
                });
            }

            if ($scope->skuList !== []) {
                $query->whereIn('sku', $scope->skuList);
            }

            return;
        }

        if ($dataset === 'campaigns') {
            if ($scope->platformIds !== []) {
                $query->whereIn('platform_id', $scope->platformIds);
            }

            if ($scope->adAccountIds !== []) {
                $query->whereIn('ad_account_id', $scope->adAccountIds);
            }

            if ($scope->storeIds !== []) {
                $query->whereIn('ad_account_id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                    $sub->select('id')
                        ->from('ad_accounts')
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('store_id', $scope->storeIds);
                });
            }

            if ($scope->campaignIds !== []) {
                $query->whereIn('id', $scope->campaignIds);
            }

            if ($scope->skuList !== []) {
                $query->whereIn('id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                    $sub->select('campaign_id')
                        ->from('ad_items')
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            }

            return;
        }

        $this->applyAccountScopeConstraintsToQuery($query, 'ad_account_id', $tenantId, $scope);

        if ($scope->campaignIds !== []) {
            $query->whereIn('campaign_id', $scope->campaignIds);
        }

        if ($scope->skuList !== []) {
            if ($dataset === 'items') {
                $query->whereIn('sku', $scope->skuList);
            } elseif ($dataset === 'ad_groups') {
                $query->whereIn('id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                    $sub->select('ad_group_id')
                        ->from('ad_items')
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            } elseif ($dataset === 'keywords') {
                $query->whereIn('ad_group_id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                    $sub->select('ad_group_id')
                        ->from('ad_items')
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            } elseif (in_array($dataset, ['negative_keywords', 'dss_line_items'], true)) {
                $query->whereIn('campaign_id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                    $sub->select('campaign_id')
                        ->from('ad_items')
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            }
        }
    }

    /**
     * @param  Builder<AdCampaign|AdGroup|AdItem|AdKeyword|AdNegativeKeyword|CatalogProduct>|QueryBuilder  $query
     */
    private function applyAccountScopeConstraintsToQuery(
        Builder|QueryBuilder $query,
        string $accountColumn,
        int $tenantId,
        ResolvedDataScope $scope,
    ): void {
        if ($scope->adAccountIds !== []) {
            $query->whereIn($accountColumn, $scope->adAccountIds);
        }

        if ($scope->storeIds !== []) {
            $query->whereIn($accountColumn, function (QueryBuilder $sub) use ($tenantId, $scope): void {
                $sub->select('id')
                    ->from('ad_accounts')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->whereIn('store_id', $scope->storeIds);
            });
        }

        if ($scope->platformIds !== []) {
            $query->whereIn($accountColumn, function (QueryBuilder $sub) use ($tenantId, $scope): void {
                $sub->select('id')
                    ->from('ad_accounts')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->whereIn('platform_id', $scope->platformIds);
            });
        }
    }

    /**
     * @param  Builder<AdCampaign|AdGroup|AdItem|AdKeyword|AdNegativeKeyword|CatalogProduct|DssLineItem>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyAdEntityFilters(Builder $query, string $dataset, array $filters): void
    {
        $platformId = $this->parsePositiveInt($filters['platform_id'] ?? null);
        $storeId = $this->parsePositiveInt($filters['store_id'] ?? null);
        $adAccountId = $this->parsePositiveInt($filters['ad_account_id'] ?? $filters['account_id'] ?? null);
        $accountType = $this->parseTrimmedString($filters['account_type'] ?? null);
        $marketplace = $this->parseTrimmedString($filters['marketplace'] ?? null);
        $brand = $this->parseTrimmedString($filters['brand'] ?? null);
        $productLine = $this->parseTrimmedString($filters['product_line'] ?? null);
        $ownerUserId = $this->parsePositiveInt($filters['owner_user_id'] ?? null);
        $campaignId = $this->parsePositiveInt($filters['campaign_id'] ?? null);
        $adGroupId = $this->parsePositiveInt($filters['ad_group_id'] ?? null);
        $creativeId = $this->parsePositiveInt($filters['creative_id'] ?? null);
        $campaignType = $this->parseTrimmedString($filters['campaign_type'] ?? null);
        $targetingType = $this->parseTrimmedString($filters['targeting_type'] ?? null);
        $matchType = $this->parseTrimmedString($filters['match_type'] ?? null);
        $status = $this->parseTrimmedString($filters['status'] ?? null);
        $syncState = $this->parseTrimmedString($filters['sync_state'] ?? null);
        $keyword = $this->parseTrimmedString($filters['keyword'] ?? $filters['search'] ?? null);

        if ($adAccountId !== null) {
            $query->where('ad_account_id', $adAccountId);
        }

        if ($dataset === 'campaigns' && $platformId !== null) {
            $query->where('platform_id', $platformId);
        }

        $needsAdAccountFilter = ($dataset !== 'campaigns' && $platformId !== null)
            || $storeId !== null
            || $accountType !== null
            || $marketplace !== null
            || $brand !== null
            || $productLine !== null
            || $ownerUserId !== null;

        if ($needsAdAccountFilter) {
            $query->whereHas('adAccount', function (Builder $acc) use (
                $dataset,
                $platformId,
                $storeId,
                $accountType,
                $marketplace,
                $brand,
                $productLine,
                $ownerUserId,
            ): void {
                if ($dataset !== 'campaigns' && $platformId !== null) {
                    $acc->where('platform_id', $platformId);
                }
                if ($storeId !== null) {
                    $acc->where('store_id', $storeId);
                }
                if ($accountType !== null) {
                    $acc->where('account_type', $accountType);
                }
                if ($marketplace !== null) {
                    $acc->where('marketplace', strtoupper($marketplace));
                }
                if ($brand !== null) {
                    $acc->where('brand', 'like', '%'.$brand.'%');
                }
                if ($productLine !== null) {
                    $acc->where('product_line', 'like', '%'.$productLine.'%');
                }
                if ($ownerUserId !== null) {
                    $acc->where('owner_user_id', $ownerUserId);
                }
            });
        }

        if ($campaignId !== null) {
            if ($dataset === 'campaigns') {
                $query->where('id', $campaignId);
            } else {
                $query->where('campaign_id', $campaignId);
            }
        }

        if ($adGroupId !== null && ! in_array($dataset, ['campaigns', 'dss_line_items'], true)) {
            if ($dataset === 'ad_groups') {
                $query->where('id', $adGroupId);
            } else {
                $query->where('ad_group_id', $adGroupId);
            }
        }

        if ($creativeId !== null && $dataset === 'dss_line_items') {
            $query->where('creative_id', $creativeId);
        }

        if ($dataset === 'campaigns') {
            if ($campaignType !== null) {
                $query->where('campaign_type', $campaignType);
            }
            if ($targetingType !== null) {
                $query->where('targeting_type', $targetingType);
            }
        } elseif ($campaignType !== null || $targetingType !== null) {
            $query->whereHas('campaign', function (Builder $cmp) use ($campaignType, $targetingType): void {
                if ($campaignType !== null) {
                    $cmp->where('campaign_type', $campaignType);
                }
                if ($targetingType !== null) {
                    $cmp->where('targeting_type', $targetingType);
                }
            });
        }

        if ($matchType !== null && in_array($dataset, ['keywords', 'negative_keywords'], true)) {
            $query->where('match_type', $matchType);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($syncState !== null) {
            $query->where('sync_state', $syncState);
        }

        if ($keyword !== null) {
            $term = '%'.$keyword.'%';
            $query->where(function (Builder $sub) use ($dataset, $term): void {
                match ($dataset) {
                    'campaigns', 'ad_groups', 'dss_line_items' => $sub
                        ->where('name', 'like', $term)
                        ->orWhere('external_id', 'like', $term),
                    'items' => $sub
                        ->where('title', 'like', $term)
                        ->orWhere('sku', 'like', $term)
                        ->orWhere('item_id', 'like', $term)
                        ->orWhere('external_id', 'like', $term),
                    'keywords', 'negative_keywords' => $sub
                        ->where('keyword_text', 'like', $term)
                        ->orWhere('external_id', 'like', $term),
                    default => null,
                };
            });
        }
    }

    /**
     * @param  Builder<AdCampaign|AdGroup|AdItem|AdKeyword|AdNegativeKeyword|CatalogProduct>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyCatalogFilters(Builder $query, array $filters): void
    {
        $platformId = $this->parsePositiveInt($filters['platform_id'] ?? null);
        $storeId = $this->parsePositiveInt($filters['store_id'] ?? null);
        $marketplace = $this->parseTrimmedString($filters['marketplace'] ?? null);
        $stockStatus = $this->parseTrimmedString($filters['stock_status'] ?? null);
        $hasBuyBox = $this->parseNullableBool($filters['has_buy_box'] ?? null);
        $retailReady = $this->parseNullableBool($filters['retail_ready'] ?? null);
        $top128Only = $this->parseNullableBool($filters['top_128_only'] ?? null);
        $searchIngridEligible = $this->parseNullableBool($filters['search_ingrid_eligible'] ?? null);
        $brand = $this->parseTrimmedString($filters['brand'] ?? null);
        $productLine = $this->parseTrimmedString($filters['product_line'] ?? null);
        $keyword = $this->parseTrimmedString($filters['keyword'] ?? $filters['search'] ?? null);

        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        if ($platformId !== null || $marketplace !== null) {
            $query->whereHas('store', function (Builder $store) use ($platformId, $marketplace): void {
                if ($platformId !== null) {
                    $store->where('platform_id', $platformId);
                }
                if ($marketplace !== null) {
                    $store->where('marketplace', strtoupper($marketplace));
                }
            });
        }

        if ($stockStatus !== null) {
            $query->where('stock_status', $stockStatus);
        }

        if ($hasBuyBox !== null) {
            $query->where('has_buy_box', $hasBuyBox);
        }

        if ($retailReady !== null) {
            $query->where('retail_ready', $retailReady);
        }

        if ($top128Only === true) {
            $query->whereNotNull('organic_rank')
                ->where('organic_rank', '>=', 1)
                ->where('organic_rank', '<=', 128);
        } elseif ($top128Only === false) {
            $query->where(static function (Builder $sub): void {
                $sub->whereNull('organic_rank')
                    ->orWhere('organic_rank', '<', 1)
                    ->orWhere('organic_rank', '>', 128);
            });
        }

        if ($searchIngridEligible === true) {
            $query->where('stock_status', 'in_stock')
                ->where('has_buy_box', true)
                ->whereNotNull('organic_rank')
                ->where('organic_rank', '>=', 1)
                ->where('organic_rank', '<=', 128)
                ->where('category_match', true);
        } elseif ($searchIngridEligible === false) {
            $query->where(static function (Builder $sub): void {
                $sub->where('stock_status', '!=', 'in_stock')
                    ->orWhere('has_buy_box', false)
                    ->orWhereNull('organic_rank')
                    ->orWhere('organic_rank', '<', 1)
                    ->orWhere('organic_rank', '>', 128)
                    ->orWhere('category_match', false);
            });
        }

        if ($brand !== null) {
            $query->where('brand', 'like', '%'.$brand.'%');
        }

        if ($productLine !== null) {
            $query->where('product_line', 'like', '%'.$productLine.'%');
        }

        if ($keyword !== null) {
            $term = '%'.$keyword.'%';
            $query->where(static function (Builder $sub) use ($term): void {
                $sub->where('item_id', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhere('brand', 'like', $term)
                    ->orWhere('category_name', 'like', $term);
            });
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildSearchTermGroupedQuery(
        int $tenantId,
        ResolvedDataScope $scope,
        array $filters,
        string $window,
        string $dateFrom,
        string $dateTo,
    ): QueryBuilder {
        $query = DB::table('ad_search_term_metrics as stm')
            ->join('ad_accounts as acc', static function ($join): void {
                $join->on('acc.id', '=', 'stm.account_id')
                    ->whereNull('acc.deleted_at');
            })
            ->join('ad_campaigns as cmp', static function ($join): void {
                $join->on('cmp.id', '=', 'stm.campaign_id')
                    ->whereNull('cmp.deleted_at');
            })
            ->join('ad_groups as grp', static function ($join): void {
                $join->on('grp.id', '=', 'stm.ad_group_id')
                    ->whereNull('grp.deleted_at');
            })
            ->where('stm.tenant_id', $tenantId)
            ->whereBetween('stm.metric_date', [$dateFrom, $dateTo]);

        if (! $scope->isAll()) {
            if (
                $scope->platformIds === []
                && $scope->storeIds === []
                && $scope->adAccountIds === []
                && $scope->skuList === []
                && $scope->campaignIds === []
            ) {
                $query->whereRaw('1 = 0');
            } else {
                $this->applyAccountScopeConstraintsToQuery($query, 'stm.account_id', $tenantId, $scope);

                if ($scope->campaignIds !== []) {
                    $query->whereIn('stm.campaign_id', $scope->campaignIds);
                }

                if ($scope->skuList !== []) {
                    $query->whereIn('stm.campaign_id', function (QueryBuilder $sub) use ($tenantId, $scope): void {
                        $sub->select('campaign_id')
                            ->from('ad_items')
                            ->where('tenant_id', $tenantId)
                            ->whereNull('deleted_at')
                            ->whereIn('sku', $scope->skuList);
                    });
                }
            }
        }

        $platformId = $this->parsePositiveInt($filters['platform_id'] ?? null);
        $storeId = $this->parsePositiveInt($filters['store_id'] ?? null);
        $adAccountId = $this->parsePositiveInt($filters['ad_account_id'] ?? $filters['account_id'] ?? null);
        $accountType = $this->parseTrimmedString($filters['account_type'] ?? null);
        $marketplace = $this->parseTrimmedString($filters['marketplace'] ?? null);
        $brand = $this->parseTrimmedString($filters['brand'] ?? null);
        $productLine = $this->parseTrimmedString($filters['product_line'] ?? null);
        $ownerUserId = $this->parsePositiveInt($filters['owner_user_id'] ?? null);
        $campaignId = $this->parsePositiveInt($filters['campaign_id'] ?? null);
        $adGroupId = $this->parsePositiveInt($filters['ad_group_id'] ?? null);
        $campaignType = $this->parseTrimmedString($filters['campaign_type'] ?? null);
        $targetingType = $this->parseTrimmedString($filters['targeting_type'] ?? null);
        $status = $this->parseTrimmedString($filters['status'] ?? null);
        $sourceType = $this->parseTrimmedString($filters['source_type'] ?? null);
        $harvestedStatus = $this->parseTrimmedString($filters['harvested_status'] ?? null);
        $keyword = $this->parseTrimmedString($filters['keyword'] ?? $filters['search'] ?? null);

        if ($platformId !== null) {
            $query->where('acc.platform_id', $platformId);
        }
        if ($storeId !== null) {
            $query->where('acc.store_id', $storeId);
        }
        if ($adAccountId !== null) {
            $query->where('stm.account_id', $adAccountId);
        }
        if ($accountType !== null) {
            $query->where('acc.account_type', $accountType);
        }
        if ($marketplace !== null) {
            $query->where('acc.marketplace', strtoupper($marketplace));
        }
        if ($brand !== null) {
            $query->where('acc.brand', 'like', '%'.$brand.'%');
        }
        if ($productLine !== null) {
            $query->where('acc.product_line', 'like', '%'.$productLine.'%');
        }
        if ($ownerUserId !== null) {
            $query->where('acc.owner_user_id', $ownerUserId);
        }
        if ($campaignId !== null) {
            $query->where('stm.campaign_id', $campaignId);
        }
        if ($adGroupId !== null) {
            $query->where('stm.ad_group_id', $adGroupId);
        }
        if ($campaignType !== null) {
            $query->where('cmp.campaign_type', $campaignType);
        }
        if ($targetingType !== null) {
            $query->where('cmp.targeting_type', $targetingType);
        }
        if ($status !== null) {
            $query->where('cmp.status', $status);
        }
        if ($sourceType !== null) {
            $query->where('stm.source_type', $sourceType);
        }
        if ($harvestedStatus !== null) {
            $query->where('stm.harvested_status', $harvestedStatus);
        }
        if ($keyword !== null) {
            $query->where('stm.search_term', 'like', '%'.$keyword.'%');
        }

        $query->select([
            'stm.account_id',
            'stm.campaign_id',
            'stm.ad_group_id',
            'stm.search_term',
            'stm.source_type',
            'stm.source_keyword_id',
            'stm.harvested_status',
            'stm.currency',
            'acc.name as ad_account_name',
            'acc.marketplace',
            'cmp.name as campaign_name',
            'grp.name as ad_group_name',
            DB::raw('SUM(stm.impressions) as impressions'),
            DB::raw('SUM(stm.clicks) as clicks'),
            DB::raw('SUM(stm.spend) as spend'),
            DB::raw("SUM(stm.sales_{$window}) as sales"),
            DB::raw("SUM(stm.orders_{$window}) as orders"),
        ])->groupBy([
            'stm.account_id',
            'stm.campaign_id',
            'stm.ad_group_id',
            'stm.search_term',
            'stm.source_type',
            'stm.source_keyword_id',
            'stm.harvested_status',
            'stm.currency',
            'acc.name',
            'acc.marketplace',
            'cmp.name',
            'grp.name',
        ]);

        $minClicks = $this->parseNonNegativeInt($filters['min_clicks'] ?? null);
        if ($minClicks !== null) {
            $query->havingRaw('SUM(stm.clicks) >= ?', [$minClicks]);
        }

        $minOrders = $this->parseNonNegativeInt($filters['min_orders'] ?? null);
        if ($minOrders !== null) {
            $query->havingRaw("SUM(stm.orders_{$window}) >= ?", [$minOrders]);
        }

        return $query;
    }

    /**
     * @param  list<int>  $entityIds
     * @param  list<int>  $accountIds
     * @return array<int, array{
     *     impressions: int,
     *     clicks: int,
     *     orders: int,
     *     units: int,
     *     spend: string,
     *     advertised_sales: string,
     *     other_sales: string,
     *     sales: string,
     *     roas: string,
     *     acos: string,
     *     tacos: string,
     *     ctr: string,
     *     cpc: string,
     *     cvr: string,
     * }>
     */
    private function aggregateDailyMetricsForChunk(
        int $tenantId,
        string $entityType,
        array $entityIds,
        array $accountIds,
        string $dateFrom,
        string $dateTo,
        string $window,
        string $displayCurrency,
    ): array {
        if ($entityIds === []) {
            return [];
        }

        $query = DB::table('ad_daily_metrics')
            ->select([
                'entity_id',
                'account_id',
                'currency',
                DB::raw('SUM(impressions) as impressions'),
                DB::raw('SUM(clicks) as clicks'),
                DB::raw('SUM(spend) as spend'),
                DB::raw("SUM(advertised_sales_{$window}) as advertised_sales"),
                DB::raw("SUM(other_sales_{$window}) as other_sales"),
                DB::raw("SUM(orders_{$window}) as orders"),
                DB::raw("SUM(units_{$window}) as units"),
            ])
            ->where('tenant_id', $tenantId)
            ->where('entity_type', $entityType)
            ->whereIn('entity_id', $entityIds)
            ->whereBetween('metric_date', [$dateFrom, $dateTo]);

        if ($accountIds !== []) {
            $query->whereIn('account_id', $accountIds);
        }

        $rows = $query
            ->groupBy(['entity_id', 'account_id', 'currency'])
            ->get();

        /** @var array<int, array{impressions: int, clicks: int, orders: int, units: int, spend: string, advertised_sales: string, other_sales: string}> $buckets */
        $buckets = [];

        foreach ($rows as $row) {
            $entityId = (int) $row->entity_id;
            $sourceCurrency = strtoupper(trim((string) ($row->currency ?? 'USD')));

            if (! isset($buckets[$entityId])) {
                $buckets[$entityId] = [
                    'impressions' => 0,
                    'clicks' => 0,
                    'orders' => 0,
                    'units' => 0,
                    'spend' => '0.00',
                    'advertised_sales' => '0.00',
                    'other_sales' => '0.00',
                ];
            }

            $buckets[$entityId]['impressions'] += (int) ($row->impressions ?? 0);
            $buckets[$entityId]['clicks'] += (int) ($row->clicks ?? 0);
            $buckets[$entityId]['orders'] += (int) ($row->orders ?? 0);
            $buckets[$entityId]['units'] += (int) ($row->units ?? 0);

            $convertedSpend = $this->convertCurrencyAmount(
                $this->metricsCalculator->normalizeDecimal((string) ($row->spend ?? '0'), 2),
                $sourceCurrency,
                $displayCurrency,
                $tenantId,
                $dateTo,
                2,
            );
            $convertedAdvSales = $this->convertCurrencyAmount(
                $this->metricsCalculator->normalizeDecimal((string) ($row->advertised_sales ?? '0'), 2),
                $sourceCurrency,
                $displayCurrency,
                $tenantId,
                $dateTo,
                2,
            );
            $convertedOtherSales = $this->convertCurrencyAmount(
                $this->metricsCalculator->normalizeDecimal((string) ($row->other_sales ?? '0'), 2),
                $sourceCurrency,
                $displayCurrency,
                $tenantId,
                $dateTo,
                2,
            );

            $buckets[$entityId]['spend'] = bcadd($buckets[$entityId]['spend'], $convertedSpend, 2);
            $buckets[$entityId]['advertised_sales'] = bcadd($buckets[$entityId]['advertised_sales'], $convertedAdvSales, 2);
            $buckets[$entityId]['other_sales'] = bcadd($buckets[$entityId]['other_sales'], $convertedOtherSales, 2);
        }

        $computed = [];
        foreach ($buckets as $entityId => $bucket) {
            $computed[$entityId] = $this->metricsCalculator->computeWindowMetrics([
                'impressions' => $bucket['impressions'],
                'clicks' => $bucket['clicks'],
                'spend' => $bucket['spend'],
                "advertised_sales_{$window}" => $bucket['advertised_sales'],
                "other_sales_{$window}" => $bucket['other_sales'],
                "orders_{$window}" => $bucket['orders'],
                "units_{$window}" => $bucket['units'],
            ], $window);
        }

        return $computed;
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return list<scalar|null>
     */
    private function mapCampaignRow(AdCampaign $campaign, string $windowLabel, string $displayCurrency, array $computed): array
    {
        /** @var AdAccount|null $account */
        $account = $campaign->adAccount;

        return [
            (int) $campaign->id,
            $campaign->external_id,
            $campaign->name,
            $account?->name,
            $account?->store?->name,
            $account?->marketplace,
            $account?->account_type,
            $account?->brand,
            $campaign->campaign_type,
            $campaign->targeting_type,
            $campaign->status,
            $campaign->sync_state,
            $account?->currency,
            $this->metricsCalculator->normalizeDecimal($campaign->daily_budget, 2),
            $campaign->total_budget !== null ? $this->metricsCalculator->normalizeDecimal($campaign->total_budget, 2) : null,
            $campaign->budget_rollover ? 'Yes' : 'No',
            $campaign->start_date?->format('Y-m-d'),
            $campaign->end_date?->format('Y-m-d'),
            ...$this->formatMetricCells($windowLabel, $displayCurrency, $computed),
        ];
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return list<scalar|null>
     */
    private function mapAdGroupRow(AdGroup $adGroup, string $windowLabel, string $displayCurrency, array $computed): array
    {
        /** @var AdAccount|null $account */
        $account = $adGroup->adAccount;

        return [
            (int) $adGroup->id,
            $adGroup->external_id,
            $adGroup->name,
            $adGroup->campaign?->name,
            $adGroup->campaign?->campaign_type,
            $adGroup->campaign?->targeting_type,
            $account?->name,
            $account?->store?->name,
            $account?->marketplace,
            $adGroup->status,
            $adGroup->sync_state,
            $account?->currency,
            $this->metricsCalculator->normalizeDecimal($adGroup->default_bid, 4),
            ...$this->formatMetricCells($windowLabel, $displayCurrency, $computed),
        ];
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return list<scalar|null>
     */
    private function mapAdItemRow(AdItem $item, string $windowLabel, string $displayCurrency, array $computed): array
    {
        /** @var AdAccount|null $account */
        $account = $item->adAccount;
        $readinessLevel = null;

        if ($item->catalogProduct instanceof CatalogProduct) {
            $verdict = $this->readinessEvaluator->evaluate($item->catalogProduct);
            $readinessLevel = $verdict['level'];
        }

        return [
            (int) $item->id,
            $item->external_id,
            $item->item_id,
            $item->sku,
            $item->title,
            $item->campaign?->name,
            $item->adGroup?->name,
            $account?->name,
            $account?->marketplace,
            $item->status,
            $item->paused_by_guard ? 'Yes' : 'No',
            $item->sync_state,
            $account?->currency,
            $item->bid !== null ? $this->metricsCalculator->normalizeDecimal($item->bid, 4) : null,
            $readinessLevel,
            ...$this->formatMetricCells($windowLabel, $displayCurrency, $computed),
        ];
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return list<scalar|null>
     */
    private function mapKeywordRow(AdKeyword $keyword, string $windowLabel, string $displayCurrency, array $computed): array
    {
        /** @var AdAccount|null $account */
        $account = $keyword->adAccount;

        return [
            (int) $keyword->id,
            $keyword->external_id,
            $keyword->keyword_text,
            $keyword->match_type,
            $keyword->campaign?->name,
            $keyword->adGroup?->name,
            $account?->name,
            $account?->marketplace,
            $keyword->status,
            $keyword->sync_state,
            $account?->currency,
            $this->metricsCalculator->normalizeDecimal($keyword->bid, 4),
            ...$this->formatMetricCells($windowLabel, $displayCurrency, $computed),
        ];
    }

    /**
     * @return list<scalar|null>
     */
    private function mapNegativeKeywordRow(AdNegativeKeyword $negativeKeyword): array
    {
        /** @var AdAccount|null $account */
        $account = $negativeKeyword->adAccount;

        return [
            (int) $negativeKeyword->id,
            $negativeKeyword->external_id,
            $negativeKeyword->keyword_text,
            $negativeKeyword->match_type,
            $negativeKeyword->ad_group_id !== null ? 'Ad Group Level' : 'Campaign Level',
            $negativeKeyword->campaign?->name,
            $negativeKeyword->adGroup?->name,
            $account?->name,
            $account?->marketplace,
            $negativeKeyword->status,
            $negativeKeyword->sync_state,
            $negativeKeyword->created_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @return list<scalar|null>
     */
    private function mapCatalogProductRow(
        CatalogProduct $product,
        int $tenantId,
        string $displayCurrency,
        string $asOfDate,
    ): array {
        $storeCurrency = strtoupper(trim((string) ($product->store?->currency ?? 'USD')));
        $verdict = $this->readinessEvaluator->evaluate($product);
        $nativePrice = $this->metricsCalculator->normalizeDecimal($product->price, 2);
        $convertedPrice = $this->convertCurrencyAmount(
            $nativePrice,
            $storeCurrency,
            $displayCurrency,
            $tenantId,
            $asOfDate,
            2,
        );

        return [
            (int) $product->id,
            $product->item_id,
            $product->sku,
            $product->title,
            $product->store?->name,
            $product->store?->marketplace,
            $product->brand,
            $product->product_line,
            $product->category_name,
            $storeCurrency,
            $nativePrice,
            $product->buy_box_price !== null ? $this->metricsCalculator->normalizeDecimal($product->buy_box_price, 2) : null,
            $displayCurrency,
            $convertedPrice,
            (int) $product->inventory_qty,
            $product->stock_status,
            $product->has_buy_box ? 'Yes' : 'No',
            $product->organic_rank !== null ? (int) $product->organic_rank : null,
            $product->category_match ? 'Yes' : 'No',
            $this->metricsCalculator->normalizeDecimal($product->rating, 2),
            (int) $product->review_count,
            (int) $product->listing_score,
            $verdict['level'],
            $verdict['search_ingrid_eligible'] ? 'Yes' : 'No',
            $product->auto_pause_on_stockout ? 'Yes' : 'No',
            $product->last_checked_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return list<scalar|null>
     */
    private function mapDssLineItemRow(DssLineItem $lineItem, string $windowLabel, string $displayCurrency, array $computed): array
    {
        /** @var AdAccount|null $account */
        $account = $lineItem->adAccount;
        $audienceSegments = is_array($lineItem->audience_segments)
            ? implode(', ', array_map(static fn (mixed $v): string => (string) $v, $lineItem->audience_segments))
            : '';
        $placementSlots = is_array($lineItem->placement_slots)
            ? implode(', ', array_map(static fn (mixed $v): string => (string) $v, $lineItem->placement_slots))
            : '';

        return [
            (int) $lineItem->id,
            $lineItem->external_id,
            $lineItem->name,
            $lineItem->campaign?->name,
            $account?->name,
            $account?->store?->name,
            $account?->marketplace,
            $lineItem->creative?->name,
            strtoupper((string) $lineItem->billing_model),
            $this->metricsCalculator->normalizeDecimal($lineItem->cpm_bid, 4),
            $this->metricsCalculator->normalizeDecimal($lineItem->budget, 2),
            $audienceSegments,
            $placementSlots,
            $lineItem->status,
            $lineItem->sync_state,
            $account?->currency,
            ...$this->formatMetricCells($windowLabel, $displayCurrency, $computed),
        ];
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return list<scalar|null>
     */
    private function formatMetricCells(string $windowLabel, string $displayCurrency, array $computed): array
    {
        return [
            $windowLabel,
            $displayCurrency,
            (int) ($computed['impressions'] ?? 0),
            (int) ($computed['clicks'] ?? 0),
            (string) ($computed['spend'] ?? '0.00'),
            (string) ($computed['advertised_sales'] ?? '0.00'),
            (string) ($computed['other_sales'] ?? '0.00'),
            (string) ($computed['sales'] ?? '0.00'),
            (int) ($computed['orders'] ?? 0),
            (int) ($computed['units'] ?? 0),
            (string) ($computed['roas'] ?? '0.0000'),
            (string) ($computed['acos'] ?? '0.00'),
            (string) ($computed['ctr'] ?? '0.00'),
            (string) ($computed['cpc'] ?? '0.0000'),
            (string) ($computed['cpm'] ?? '0.0000'),
            (string) ($computed['cvr'] ?? '0.00'),
        ];
    }

    private function convertCurrencyAmount(
        string $amount,
        string $fromCurrency,
        string $toCurrency,
        int $tenantId,
        string $asOfDate,
        int $scale,
    ): string {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === $to) {
            return $this->metricsCalculator->normalizeDecimal($amount, $scale);
        }

        try {
            return $this->currencyConverter->convert($amount, $from, $to, $tenantId, $asOfDate, $scale);
        } catch (RuntimeException) {
            // Try latest available rate as of today when historical filter precedes effective_date.
        }

        try {
            return $this->currencyConverter->convert($amount, $from, $to, $tenantId, null, $scale);
        } catch (RuntimeException) {
            // Fall through to USD pivot if direct/inverse pair is unavailable.
        }

        if ($from !== 'USD' && $to !== 'USD') {
            $usdAmount = $this->convertCurrencyAmount($amount, $from, 'USD', $tenantId, $asOfDate, $scale + 4);

            return $this->convertCurrencyAmount($usdAmount, 'USD', $to, $tenantId, $asOfDate, $scale);
        }

        throw new RuntimeException(sprintf('Exchange rate not found for %s -> %s.', $from, $to));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(int $tenantId, array $filters, string $dataset): array
    {
        $rawFrom = $this->parseTrimmedString($filters['date_from'] ?? null);
        $rawTo = $this->parseTrimmedString($filters['date_to'] ?? null);

        if ($rawFrom !== null && $rawTo !== null) {
            $from = Carbon::parse($rawFrom, 'UTC')->format('Y-m-d');
            $to = Carbon::parse($rawTo, 'UTC')->format('Y-m-d');

            return $from <= $to ? [$from, $to] : [$to, $from];
        }

        $table = $dataset === 'search_terms' ? 'ad_search_term_metrics' : 'ad_daily_metrics';
        $maxDate = DB::table($table)
            ->where('tenant_id', $tenantId)
            ->max('metric_date');

        $fallbackEnd = is_string($maxDate) && $maxDate !== ''
            ? Carbon::parse($maxDate, 'UTC')
            : Carbon::now('UTC');

        if ($rawTo !== null) {
            $toDate = Carbon::parse($rawTo, 'UTC');
            $fromDate = $toDate->copy()->subDays(29);

            return [$fromDate->format('Y-m-d'), $toDate->format('Y-m-d')];
        }

        if ($rawFrom !== null) {
            $fromDate = Carbon::parse($rawFrom, 'UTC');
            $toDate = $fallbackEnd->greaterThanOrEqualTo($fromDate) ? $fallbackEnd : $fromDate->copy();

            return [$fromDate->format('Y-m-d'), $toDate->format('Y-m-d')];
        }

        return [
            $fallbackEnd->copy()->subDays(29)->format('Y-m-d'),
            $fallbackEnd->format('Y-m-d'),
        ];
    }

    private function resolveTenantIdForUser(User $user): ?int
    {
        if ($this->tenantContext->hasTenant()) {
            $tenantId = (int) $this->tenantContext->tenantId();
            if (! $user->is_platform_admin && (int) $user->tenant_id !== $tenantId) {
                return null;
            }

            return $tenantId;
        }

        if (! $user->is_platform_admin && $user->tenant_id !== null) {
            return (int) $user->tenant_id;
        }

        return null;
    }

    private function assertDataset(string $dataset): string
    {
        $normalized = strtolower(trim($dataset));
        if (! in_array($normalized, self::SUPPORTED_DATASETS, true)) {
            throw new InvalidArgumentException("Unsupported export dataset: {$dataset}");
        }

        return $normalized;
    }

    private function normalizeWindow(?string $window): string
    {
        if ($window === null || trim($window) === '') {
            return '14d';
        }

        $normalized = strtolower(trim($window));
        if (! in_array($normalized, self::SUPPORTED_WINDOWS, true)) {
            throw new InvalidArgumentException("Unsupported attribution window: {$window}");
        }

        return $normalized;
    }

    private function normalizeCurrency(?string $currency, ?int $tenantId = null): string
    {
        if ($currency !== null && trim($currency) !== '') {
            return strtoupper(trim($currency));
        }

        if ($tenantId !== null) {
            $tenant = Tenant::query()->find($tenantId);
            if ($tenant instanceof Tenant && trim((string) $tenant->default_currency) !== '') {
                return strtoupper(trim((string) $tenant->default_currency));
            }
        }

        return 'USD';
    }

    private function metricEntityTypeForDataset(string $dataset): ?string
    {
        return match ($dataset) {
            'campaigns' => 'campaign',
            'ad_groups' => 'ad_group',
            'items' => 'item',
            'keywords' => 'keyword',
            'dss_line_items' => 'dss_line_item',
            default => null,
        };
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && ctype_digit(trim($value))) {
            $parsed = (int) trim($value);

            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    private function parseNonNegativeInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && ctype_digit(trim($value))) {
            return (int) trim($value);
        }

        return null;
    }

    private function parseTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function parseNullableBool(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    private function parseNullableDecimalFilter(mixed $value, int $scale): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }

        return $this->metricsCalculator->normalizeDecimal($value, $scale);
    }
}
