<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\Role;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardAndAnalyticsApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private User $superAdmin;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private Store $wmUs3p;

    private AdAccount $acc1001;

    private AdAccount $acc1003;

    private AdCampaign $cmp1001;

    private AdGroup $ag1002A;

    /**
     * @var array<int, string>
     */
    private array $tokenCache = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();

        $this->acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();

        $this->superAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'superadmin@adops.test')->firstOrFail();
        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();

        $this->wmUs3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-3P-01')->firstOrFail();
        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();
        $this->cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $this->ag1002A = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();
    }

    public function test_dashboard_kpi_returns_all_eight_kpis_sales_split_pop_changes_and_scope_summary(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);

        $resp = $this->getJson('/api/v1/dashboard/kpi', $headers);
        $resp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.attribution_window', '14d')
            ->assertJsonPath('data.period.date_from', '2026-11-07')
            ->assertJsonPath('data.period.date_to', '2026-12-06')
            ->assertJsonPath('data.period.days', 30)
            ->assertJsonPath('data.period.previous_date_from', '2026-10-08')
            ->assertJsonPath('data.period.previous_date_to', '2026-11-06')
            ->assertJsonPath('data.scope_summary.accounts_count', 4)
            ->assertJsonPath('data.scope_summary.stores_count', 3)
            ->assertJsonCount(8, 'data.kpis');

        $current = (array) $resp->json('data.current');
        $previous = (array) $resp->json('data.previous');

        foreach ([$current, $previous] as $snapshot) {
            foreach ([
                'impressions',
                'clicks',
                'orders',
                'units',
                'spend',
                'advertised_sales',
                'other_sales',
                'sales',
                'roas',
                'acos',
                'tacos',
                'ctr',
                'cpc',
                'cvr',
                'advertised_sales_share',
                'other_sales_share',
                'store_total_sales',
                'organic_sales',
            ] as $key) {
                $this->assertArrayHasKey($key, $snapshot);
            }

            $this->assertSame(
                0,
                bccomp((string) $snapshot['sales'], bcadd((string) $snapshot['advertised_sales'], (string) $snapshot['other_sales'], 2), 2),
            );
            $this->assertSame(1, bccomp((string) $snapshot['advertised_sales'], '0.00', 2));
            $this->assertSame(1, bccomp((string) $snapshot['other_sales'], '0.00', 2));
            $this->assertSame(1, bccomp((string) $snapshot['store_total_sales'], (string) $snapshot['sales'], 2));
        }

        // Verify 8 ordered KPI cards & formats
        $expectedKpiSpecs = [
            ['key' => 'spend', 'format' => 'currency', 'higher_is_better' => false],
            ['key' => 'sales', 'format' => 'currency', 'higher_is_better' => true],
            ['key' => 'roas', 'format' => 'ratio', 'higher_is_better' => true],
            ['key' => 'acos', 'format' => 'percent', 'higher_is_better' => false],
            ['key' => 'tacos', 'format' => 'percent', 'higher_is_better' => false],
            ['key' => 'ctr', 'format' => 'percent', 'higher_is_better' => true],
            ['key' => 'cpc', 'format' => 'currency4', 'higher_is_better' => false],
            ['key' => 'cvr', 'format' => 'percent', 'higher_is_better' => true],
        ];

        $kpis = (array) $resp->json('data.kpis');
        foreach ($expectedKpiSpecs as $index => $spec) {
            $card = (array) ($kpis[$index] ?? []);
            $this->assertSame($spec['key'], $card['key'] ?? null);
            $this->assertSame($spec['format'], $card['format'] ?? null);
            $this->assertSame($spec['higher_is_better'], $card['higher_is_better'] ?? null);
            $this->assertArrayHasKey('value', $card);
            $this->assertArrayHasKey('previous_value', $card);
            $this->assertArrayHasKey('delta', $card);
            $this->assertArrayHasKey('change_pct', $card);
            $this->assertContains($card['direction'] ?? null, ['up', 'down', 'flat']);
        }

        // Sales card breakdown matches current Advertised + Other SKU Sales
        $salesCard = (array) $kpis[1];
        $this->assertSame($current['advertised_sales'], $salesCard['breakdown']['advertised_sales'] ?? null);
        $this->assertSame($current['other_sales'], $salesCard['breakdown']['other_sales'] ?? null);
        $this->assertSame($current['advertised_sales_share'], $salesCard['breakdown']['advertised_share'] ?? null);
        $this->assertSame($current['other_sales_share'], $salesCard['breakdown']['other_share'] ?? null);

        // TACoS card exposes store_total_sales & organic_sales
        $tacosCard = (array) $kpis[4];
        $this->assertSame($current['store_total_sales'], $tacosCard['store_total_sales'] ?? null);
        $this->assertSame($current['organic_sales'], $tacosCard['organic_sales'] ?? null);

        // Changes map covers all 14 metrics
        $changes = (array) $resp->json('data.changes');
        foreach ([
            'spend',
            'sales',
            'advertised_sales',
            'other_sales',
            'roas',
            'acos',
            'tacos',
            'ctr',
            'cpc',
            'cvr',
            'impressions',
            'clicks',
            'orders',
            'units',
        ] as $metricKey) {
            $this->assertArrayHasKey($metricKey, $changes);
            $this->assertArrayHasKey('current', $changes[$metricKey]);
            $this->assertArrayHasKey('previous', $changes[$metricKey]);
            $this->assertArrayHasKey('delta', $changes[$metricKey]);
            $this->assertArrayHasKey('change_pct', $changes[$metricKey]);
            $this->assertArrayHasKey('direction', $changes[$metricKey]);
        }

        // Dimension filtering narrows scope_summary cleanly
        $caResp = $this->getJson('/api/v1/dashboard/kpi?marketplace=CA', $headers);
        $caResp->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 1)
            ->assertJsonPath('data.scope_summary.stores_count', 1);

        $us3pResp = $this->getJson("/api/v1/dashboard/kpi?store_id={$this->wmUs3p->id}", $headers);
        $us3pResp->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 2)
            ->assertJsonPath('data.scope_summary.stores_count', 1);

        $onePResp = $this->getJson('/api/v1/dashboard/kpi?account_type=1p_supplier', $headers);
        $onePResp->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 1)
            ->assertJsonPath('data.scope_summary.stores_count', 1);
    }

    public function test_dashboard_trends_granularities_gap_filling_compare_and_annotations(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);

        // 1. Day granularity with trailing unseeded dates (Dec 7-9) verifies contiguous gap-filling + compare alignment
        $dayResp = $this->getJson(
            '/api/v1/dashboard/trends?date_from=2026-12-04&date_to=2026-12-09&granularity=day&compare=true',
            $headers,
        );
        $dayResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.granularity', 'day')
            ->assertJsonPath('data.compare', true)
            ->assertJsonCount(6, 'data.series')
            ->assertJsonCount(6, 'data.previous_series');

        $series = (array) $dayResp->json('data.series');
        $prevSeries = (array) $dayResp->json('data.previous_series');
        $this->assertSame(
            ['2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09'],
            array_column($series, 'bucket_key'),
        );

        // Seeded Dec 4-6 have positive metrics; Dec 7-9 are gap-filled zeros
        $this->assertSame(1, bccomp((string) $series[0]['spend'], '0.00', 2));
        $this->assertSame(0, (int) $series[3]['impressions']);
        $this->assertSame('0.00', (string) $series[3]['spend']);
        $this->assertSame('0.00', (string) $series[3]['sales']);
        $this->assertSame('0.0000', (string) $series[3]['roas']);
        $this->assertSame('0.00', (string) $series[4]['tacos']);
        $this->assertSame('0.00', (string) $series[5]['ctr']);

        // Previous series aligns index-by-index via aligned_bucket_key
        foreach ($series as $idx => $point) {
            $this->assertSame($point['bucket_key'], $prevSeries[$idx]['aligned_bucket_key'] ?? null);
            $this->assertArrayHasKey('bucket_key', $prevSeries[$idx]);
        }
        $this->assertIsArray($dayResp->json('data.previous_totals'));

        // Verify bucket ratio calculation on Dec 5
        $calc = app(MetricsCalculator::class);
        $dec5 = (array) $series[1];
        $this->assertSame(
            $calc->divide((string) $dec5['sales'], (string) $dec5['spend'], 4),
            (string) $dec5['roas'],
        );
        $this->assertSame(
            0,
            bccomp((string) $dec5['sales'], bcadd((string) $dec5['advertised_sales'], (string) $dec5['other_sales'], 2), 2),
        );

        // 2. Compare = false returns null previous_totals and empty previous_series
        $noCompareResp = $this->getJson(
            '/api/v1/dashboard/trends?date_from=2026-11-20&date_to=2026-11-26&granularity=day&compare=false',
            $headers,
        );
        $noCompareResp->assertStatus(200)
            ->assertJsonPath('data.compare', false)
            ->assertJsonPath('data.previous_totals', null)
            ->assertJsonPath('data.previous_series', []);

        // 3. Week granularity (ISO Mondays)
        $weekResp = $this->getJson(
            '/api/v1/dashboard/trends?date_from=2026-11-02&date_to=2026-11-29&granularity=week&compare=true',
            $headers,
        );
        $weekResp->assertStatus(200)
            ->assertJsonPath('data.granularity', 'week')
            ->assertJsonCount(4, 'data.series')
            ->assertJsonCount(4, 'data.previous_series');
        $this->assertSame(
            ['2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23'],
            array_column((array) $weekResp->json('data.series'), 'bucket_key'),
        );

        // 4. Month granularity + full 90d annotations + event_types filtering (CSV and array)
        $monthResp = $this->getJson(
            '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month',
            $headers,
        );
        $monthResp->assertStatus(200)
            ->assertJsonPath('data.granularity', 'month')
            ->assertJsonCount(4, 'data.series');
        $this->assertSame(
            ['2026-09', '2026-10', '2026-11', '2026-12'],
            array_column((array) $monthResp->json('data.series'), 'bucket_key'),
        );

        $annotations = (array) $monthResp->json('data.annotations');
        $this->assertCount(19, $annotations);
        foreach ($annotations as $anno) {
            foreach ([
                'id',
                'account_id',
                'account_name',
                'entity_type',
                'entity_id',
                'event_date',
                'bucket_key',
                'event_at',
                'event_type',
                'title',
                'detail',
                'actor_name',
            ] as $field) {
                $this->assertArrayHasKey($field, $anno);
            }
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', (string) $anno['bucket_key']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $anno['event_at']);
        }

        // CSV event_types filter
        $csvAnnoResp = $this->getJson(
            '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month&event_types=manual_bid_change,stockout',
            $headers,
        );
        $csvAnnoResp->assertStatus(200);
        $csvAnnotations = (array) $csvAnnoResp->json('data.annotations');
        $this->assertNotEmpty($csvAnnotations);
        foreach ($csvAnnotations as $anno) {
            $this->assertContains($anno['event_type'], ['manual_bid_change', 'stockout']);
        }

        // Array event_types[] filter
        $arrAnnoResp = $this->getJson(
            '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month&event_types[]=budget_change&event_types[]=lost_buy_box',
            $headers,
        );
        $arrAnnoResp->assertStatus(200);
        $arrAnnotations = (array) $arrAnnoResp->json('data.annotations');
        $this->assertNotEmpty($arrAnnotations);
        foreach ($arrAnnotations as $anno) {
            $this->assertContains($anno['event_type'], ['budget_change', 'lost_buy_box']);
        }
    }

    public function test_analytics_drilldown_all_eleven_levels_navigation_sorting_search_and_pagination(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);

        $expectedLevels = [
            'platform' => 'marketplace',
            'marketplace' => 'store',
            'store' => 'account_type',
            'account_type' => 'account',
            'account' => 'brand',
            'brand' => 'product_line',
            'product_line' => 'owner',
            'owner' => 'campaign',
            'campaign' => 'ad_group',
            'ad_group' => 'keyword',
            'keyword' => null,
            'dss_line_item' => null,
        ];

        foreach ($expectedLevels as $level => $nextLevel) {
            $resp = $this->getJson("/api/v1/analytics/drilldown?level={$level}&per_page=100", $headers);
            $resp->assertStatus(200)
                ->assertJsonPath('code', ApiResponse::CODE_OK)
                ->assertJsonPath('data.level', $level)
                ->assertJsonPath('data.next_level', $nextLevel)
                ->assertJsonPath('data.available_levels', array_keys($expectedLevels));

            $items = (array) $resp->json('data.items');
            $this->assertNotEmpty($items, "Drilldown level {$level} returned no items");

            foreach ($items as $item) {
                $this->assertSame($level, $item['level'] ?? null);
                $expectedItemNextLevel = ($level === 'campaign' && (($item['meta']['campaign_type'] ?? null) === 'dss'))
                    ? 'dss_line_item'
                    : $nextLevel;
                $this->assertSame($expectedItemNextLevel, $item['next_level'] ?? null);
                $this->assertArrayHasKey('dimension_key', $item);
                $this->assertArrayHasKey('label', $item);
                $this->assertArrayHasKey('metrics', $item);
                $this->assertArrayHasKey('spend_share', $item);
                $this->assertArrayHasKey('sales_share', $item);
            }
        }

        // Sequential drilldown chain: store -> account -> campaign -> ad_group -> keyword
        $storeResp = $this->getJson("/api/v1/analytics/drilldown?level=account&store_id={$this->wmUs3p->id}", $headers);
        $storeResp->assertStatus(200)->assertJsonPath('data.pagination.total', 2);

        $groupKeywordsResp = $this->getJson("/api/v1/analytics/drilldown?level=keyword&ad_group_id={$this->ag1002A->id}", $headers);
        $groupKeywordsResp->assertStatus(200)->assertJsonPath('data.pagination.total', 3);
        foreach ((array) $groupKeywordsResp->json('data.items') as $kwItem) {
            $this->assertSame($this->ag1002A->id, (int) ($kwItem['meta']['ad_group_id'] ?? 0));
        }

        // Decimal metric sorting (roas asc & spend desc)
        $roasAscResp = $this->getJson('/api/v1/analytics/drilldown?level=campaign&sort_by=roas&sort_dir=asc', $headers);
        $roasAscResp->assertStatus(200);
        $roasValues = collect((array) $roasAscResp->json('data.items'))->pluck('metrics.roas')->all();
        for ($i = 0; $i < count($roasValues) - 1; $i++) {
            $this->assertLessThanOrEqual(0, bccomp((string) $roasValues[$i], (string) $roasValues[$i + 1], 4));
        }

        // Integer metric sorting (clicks desc)
        $clicksDescResp = $this->getJson('/api/v1/analytics/drilldown?level=campaign&sort_by=clicks&sort_dir=desc', $headers);
        $clicksDescResp->assertStatus(200);
        $clickValues = collect((array) $clicksDescResp->json('data.items'))->pluck('metrics.clicks')->all();
        for ($i = 0; $i < count($clickValues) - 1; $i++) {
            $this->assertGreaterThanOrEqual((int) $clickValues[$i + 1], (int) $clickValues[$i]);
        }

        // Keyword search filter
        $searchResp = $this->getAs($this->acmeAdmin, '/api/v1/analytics/drilldown?level=campaign&keyword=Air%20Fryer');
        $searchResp->assertStatus(200)->assertJsonPath('data.pagination.total', 1);

        $kitchenSearchResp = $this->getAs($this->acmeAdmin, '/api/v1/analytics/drilldown?level=campaign&keyword=Kitchen');
        $kitchenSearchResp->assertStatus(200)->assertJsonPath('data.pagination.total', 2);

        // Pagination
        $pagedResp = $this->getJson('/api/v1/analytics/drilldown?level=keyword&page=2&per_page=5&sort_by=spend&sort_dir=desc', $headers);
        $pagedResp->assertStatus(200)
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.per_page', 5)
            ->assertJsonPath('data.pagination.total', 23)
            ->assertJsonPath('data.pagination.last_page', 5)
            ->assertJsonCount(5, 'data.items');
    }

    public function test_analytics_placements_returns_full_5x3_matrix_totals_and_shares(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);

        $resp = $this->getJson('/api/v1/analytics/placements?marketplace=US&display_currency=USD', $headers);
        $resp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.placements', ['search_ingrid', 'buy_box', 'item_page', 'home_page', 'search_carousel'])
            ->assertJsonPath('data.devices', ['desktop', 'mobile', 'app'])
            ->assertJsonCount(15, 'data.cells')
            ->assertJsonCount(5, 'data.by_placement')
            ->assertJsonCount(3, 'data.by_device');

        $summary = (array) $resp->json('data.summary');
        $cells = (array) $resp->json('data.cells');
        $matrix = (array) $resp->json('data.matrix');
        $byPlacement = (array) $resp->json('data.by_placement');
        $byDevice = (array) $resp->json('data.by_device');

        // Verify exact sums across all 15 cells for single-currency US USD accounts
        $sumImpressions = 0;
        $sumClicks = 0;
        $sumOrders = 0;
        $sumSpend = '0.00';
        $sumSales = '0.00';

        foreach ($cells as $cell) {
            $placement = (string) $cell['placement_type'];
            $device = (string) $cell['device_type'];
            $this->assertArrayHasKey($placement, $matrix);
            $this->assertArrayHasKey($device, $matrix[$placement]);
            $this->assertSame($cell['spend'], $matrix[$placement][$device]['spend'] ?? null);
            $this->assertArrayHasKey('spend_share', $cell);
            $this->assertArrayHasKey('sales_share', $cell);
            $this->assertArrayHasKey('metrics', $cell);

            $sumImpressions += (int) $cell['impressions'];
            $sumClicks += (int) $cell['clicks'];
            $sumOrders += (int) $cell['orders'];
            $sumSpend = bcadd($sumSpend, (string) $cell['spend'], 2);
            $sumSales = bcadd($sumSales, (string) $cell['sales'], 2);
        }

        $this->assertSame((int) $summary['impressions'], $sumImpressions);
        $this->assertSame((int) $summary['clicks'], $sumClicks);
        $this->assertSame((int) $summary['orders'], $sumOrders);
        $this->assertSame((string) $summary['spend'], $sumSpend);
        $this->assertSame((string) $summary['sales'], $sumSales);

        // Placement & device rollups match summary
        $this->assertSame(
            (int) $summary['impressions'],
            array_sum(array_map(static fn (array $r): int => (int) $r['impressions'], $byPlacement)),
        );
        $this->assertSame(
            (int) $summary['impressions'],
            array_sum(array_map(static fn (array $r): int => (int) $r['impressions'], $byDevice)),
        );

        // search_ingrid / mobile holds highest weight (24% of total)
        $searchIngridMobile = (array) $matrix['search_ingrid']['mobile'];
        $homePageApp = (array) $matrix['home_page']['app'];
        $this->assertSame(1, bccomp((string) $searchIngridMobile['spend_share'], (string) $homePageApp['spend_share'], 2));
    }

    public function test_analytics_quadrant_modes_benchmarks_and_classification(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);
        $calc = app(MetricsCalculator::class);

        // 1. Default spend_roas on campaigns
        $roasResp = $this->getJson('/api/v1/analytics/quadrant?entity_type=campaign&mode=spend_roas', $headers);
        $roasResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.entity_type', 'campaign')
            ->assertJsonPath('data.mode', 'spend_roas')
            ->assertJsonPath('data.x_metric', 'spend')
            ->assertJsonPath('data.y_metric', 'roas')
            ->assertJsonPath('data.size_metric', 'sales')
            ->assertJsonPath('data.higher_y_is_better', true)
            ->assertJsonPath('data.benchmark_source.x', 'mean')
            ->assertJsonPath('data.benchmark_source.y', 'weighted_total')
            ->assertJsonCount(11, 'data.items');

        $items = (array) $roasResp->json('data.items');
        $xBench = (string) $roasResp->json('data.x_benchmark');
        $yBench = (string) $roasResp->json('data.y_benchmark');
        $summary = (array) $roasResp->json('data.summary');

        // X benchmark = arithmetic mean of plotted items; Y benchmark = weighted total ROAS
        $sumX = '0.00';
        foreach ($items as $item) {
            $sumX = bcadd($sumX, (string) $item['x'], 2);
        }
        $expectedXBench = $calc->divide($sumX, (string) count($items), 2);
        $this->assertSame($expectedXBench, $xBench);
        $this->assertSame((string) $summary['roas'], $yBench);

        // Verify each point's quadrant classification and counts
        $counts = ['star' => 0, 'potential' => 0, 'waste' => 0, 'observe' => 0];
        foreach ($items as $item) {
            $highX = bccomp((string) $item['x'], $xBench, 6) >= 0;
            $goodY = bccomp((string) $item['y'], $yBench, 6) >= 0;
            $expectedQ = match (true) {
                $highX && $goodY => 'star',
                ! $highX && $goodY => 'potential',
                $highX && ! $goodY => 'waste',
                default => 'observe',
            };
            $this->assertSame($expectedQ, $item['quadrant']);
            $counts[$expectedQ]++;
        }

        $qCounts = (array) $roasResp->json('data.quadrant_counts');
        $this->assertSame($counts['star'], $qCounts['star']);
        $this->assertSame($counts['potential'], $qCounts['potential']);
        $this->assertSame($counts['waste'], $qCounts['waste']);
        $this->assertSame($counts['observe'], $qCounts['observe']);
        $this->assertSame(count($items), $qCounts['total']);

        // 2. spend_acos (lower Y is better -> higher_y_is_better = false)
        $acosResp = $this->getJson('/api/v1/analytics/quadrant?entity_type=campaign&mode=spend_acos', $headers);
        $acosResp->assertStatus(200)
            ->assertJsonPath('data.x_metric', 'spend')
            ->assertJsonPath('data.y_metric', 'acos')
            ->assertJsonPath('data.higher_y_is_better', false);

        $acosXBench = (string) $acosResp->json('data.x_benchmark');
        $acosYBench = (string) $acosResp->json('data.y_benchmark');
        foreach ((array) $acosResp->json('data.items') as $item) {
            $highX = bccomp((string) $item['x'], $acosXBench, 6) >= 0;
            $goodY = bccomp((string) $item['y'], $acosYBench, 6) <= 0;
            $expectedQ = match (true) {
                $highX && $goodY => 'star',
                ! $highX && $goodY => 'potential',
                $highX && ! $goodY => 'waste',
                default => 'observe',
            };
            $this->assertSame($expectedQ, $item['quadrant']);
        }

        // 3. clicks_cvr & custom benchmarks + limit across entity types
        $clicksCvrResp = $this->getJson(
            '/api/v1/analytics/quadrant?entity_type=keyword&mode=clicks_cvr&x_benchmark=100&y_benchmark=10.00&limit=5',
            $headers,
        );
        $clicksCvrResp->assertStatus(200)
            ->assertJsonPath('data.entity_type', 'keyword')
            ->assertJsonPath('data.mode', 'clicks_cvr')
            ->assertJsonPath('data.x_metric', 'clicks')
            ->assertJsonPath('data.y_metric', 'cvr')
            ->assertJsonPath('data.size_metric', 'orders')
            ->assertJsonPath('data.higher_y_is_better', true)
            ->assertJsonPath('data.x_benchmark', '100.00')
            ->assertJsonPath('data.y_benchmark', '10.00')
            ->assertJsonPath('data.benchmark_source.x', 'custom')
            ->assertJsonPath('data.benchmark_source.y', 'custom')
            ->assertJsonCount(5, 'data.items');

        foreach (['ad_group', 'item', 'account'] as $entityType) {
            $this->getJson("/api/v1/analytics/quadrant?entity_type={$entityType}&mode=spend_roas", $headers)
                ->assertStatus(200)
                ->assertJsonPath('data.entity_type', $entityType)
                ->assertJsonStructure(['data' => ['items', 'quadrant_counts', 'summary']]);
        }
    }

    public function test_analytics_funnel_stages_conversion_rates_and_unit_economics(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);
        $calc = app(MetricsCalculator::class);

        $resp = $this->getJson('/api/v1/analytics/funnel', $headers);
        $resp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonCount(5, 'data.stages');

        $stages = (array) $resp->json('data.stages');
        $this->assertSame(
            ['impressions', 'clicks', 'orders', 'units', 'sales'],
            array_column($stages, 'key'),
        );

        $totals = (array) $resp->json('data.totals');
        $conversions = (array) $resp->json('data.conversions');

        $impressions = (int) $totals['impressions'];
        $clicks = (int) $totals['clicks'];
        $orders = (int) $totals['orders'];
        $units = (int) $totals['units'];
        $spend = (string) $totals['spend'];
        $sales = (string) $totals['sales'];

        $this->assertSame($totals['ctr'], $conversions['ctr']);
        $this->assertSame($totals['cvr'], $conversions['cvr']);
        $this->assertSame(
            $calc->divide(bcmul((string) $orders, '100', 0), (string) $impressions, 4),
            (string) $conversions['impression_to_order_rate'],
        );
        $this->assertSame(
            $calc->divide((string) $units, (string) $orders, 2),
            (string) $conversions['units_per_order'],
        );
        $this->assertSame(
            $calc->divide($sales, (string) $orders, 2),
            (string) $conversions['aov'],
        );
        $this->assertSame(
            $calc->divide($spend, (string) $orders, 2),
            (string) $conversions['cost_per_order'],
        );
        $this->assertSame(
            $calc->divide($sales, (string) $clicks, 4),
            (string) $conversions['revenue_per_click'],
        );

        // Stage-by-stage verification
        $this->assertSame('100.00', $stages[0]['cumulative_conversion_rate']);
        $this->assertNull($stages[0]['step_conversion_rate']);
        $this->assertSame($conversions['ctr'], $stages[1]['step_conversion_rate']);
        $this->assertSame($conversions['ctr'], $stages[1]['cumulative_conversion_rate']);
        $this->assertSame($conversions['cvr'], $stages[2]['step_conversion_rate']);
        $this->assertSame($conversions['impression_to_order_rate'], $stages[2]['cumulative_conversion_rate']);
        $this->assertSame($conversions['units_per_order'], $stages[3]['units_per_order']);
        $this->assertSame($totals['advertised_sales'], $stages[4]['advertised_sales']);
        $this->assertSame($totals['other_sales'], $stages[4]['other_sales']);
        $this->assertSame($conversions['aov'], $stages[4]['aov']);
        $this->assertSame('USD', $stages[4]['currency']);
    }

    public function test_attribution_window_switching_3d_14d_30d_is_monotonically_non_decreasing(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);

        $extractMetrics = [
            '/api/v1/dashboard/kpi' => static fn (array $d): array => (array) $d['current'],
            '/api/v1/dashboard/trends' => static fn (array $d): array => (array) $d['totals'],
            '/api/v1/analytics/drilldown?level=campaign' => static fn (array $d): array => (array) $d['summary'],
            '/api/v1/analytics/placements' => static fn (array $d): array => (array) $d['summary'],
            '/api/v1/analytics/quadrant?entity_type=campaign' => static fn (array $d): array => (array) $d['summary'],
            '/api/v1/analytics/funnel' => static fn (array $d): array => (array) $d['totals'],
        ];

        foreach ($extractMetrics as $uri => $extractor) {
            $sep = str_contains($uri, '?') ? '&' : '?';
            $r3 = $this->getJson("{$uri}{$sep}attribution_window=3d&display_currency=USD", $headers)->assertStatus(200);
            $r14 = $this->getJson("{$uri}{$sep}attribution_window=14d&display_currency=USD", $headers)->assertStatus(200);
            $r30 = $this->getJson("{$uri}{$sep}attribution_window=30d&display_currency=USD", $headers)->assertStatus(200);

            $r3->assertJsonPath('data.attribution_window', '3d');
            $r14->assertJsonPath('data.attribution_window', '14d');
            $r30->assertJsonPath('data.attribution_window', '30d');

            $m3 = $extractor((array) $r3->json('data'));
            $m14 = $extractor((array) $r14->json('data'));
            $m30 = $extractor((array) $r30->json('data'));

            // Spend, impressions, clicks stay invariant across attribution windows
            $this->assertSame($m3['spend'], $m14['spend'], "Spend changed on {$uri}");
            $this->assertSame($m14['spend'], $m30['spend'], "Spend changed on {$uri}");
            $this->assertSame($m3['impressions'], $m14['impressions'], "Impressions changed on {$uri}");
            $this->assertSame($m3['clicks'], $m14['clicks'], "Clicks changed on {$uri}");

            // Sales, advertised_sales, other_sales, orders, units satisfy 3d <= 14d <= 30d
            foreach (['sales', 'advertised_sales', 'other_sales'] as $decimalKey) {
                $this->assertGreaterThanOrEqual(0, bccomp((string) $m14[$decimalKey], (string) $m3[$decimalKey], 2), "{$uri} {$decimalKey} 14d < 3d");
                $this->assertGreaterThanOrEqual(0, bccomp((string) $m30[$decimalKey], (string) $m14[$decimalKey], 2), "{$uri} {$decimalKey} 30d < 14d");
            }

            $this->assertGreaterThanOrEqual((int) $m3['orders'], (int) $m14['orders'], "{$uri} orders 14d < 3d");
            $this->assertGreaterThanOrEqual((int) $m14['orders'], (int) $m30['orders'], "{$uri} orders 30d < 14d");

            $this->assertGreaterThanOrEqual((int) $m3['units'], (int) $m14['units'], "{$uri} units 14d < 3d");
            $this->assertGreaterThanOrEqual((int) $m14['units'], (int) $m30['units'], "{$uri} units 30d < 14d");
        }
    }

    public function test_rbac_enforcement_across_all_six_endpoints(): void
    {
        $endpoints = [
            '/api/v1/dashboard/kpi' => 'dashboard.view',
            '/api/v1/dashboard/trends' => 'dashboard.view',
            '/api/v1/analytics/drilldown' => 'analytics.drilldown.view',
            '/api/v1/analytics/placements' => 'analytics.placements.view',
            '/api/v1/analytics/quadrant' => 'analytics.quadrant.view',
            '/api/v1/analytics/funnel' => 'analytics.funnel.view',
        ];

        // 1. Unauthenticated -> 401 (code 40101)
        foreach (array_keys($endpoints) as $uri) {
            $this->getJson($uri)
                ->assertStatus(401)
                ->assertJsonPath('code', ApiResponse::CODE_UNAUTHENTICATED);
        }

        // 2. Seeded ad_operator and analyst both succeed on all 6 endpoints
        foreach ([$this->acmeOperator, $this->acmeAnalyst] as $roleUser) {
            foreach (array_keys($endpoints) as $uri) {
                $this->getAs($roleUser, $uri)
                    ->assertStatus(200)
                    ->assertJsonPath('code', ApiResponse::CODE_OK);
            }
        }

        // 3. User with no dashboard/analytics permissions gets 403 (code 40301) on all 6 endpoints
        $limitedRole = app(TenantContext::class)->runInTenant((int) $this->acme->id, function (): Role {
            /** @var Role $role */
            $role = Role::query()->create([
                'tenant_id' => $this->acme->id,
                'name' => 'settings_viewer_only',
                'guard_name' => 'web',
                'display_name' => 'Settings Viewer Only',
                'is_system' => false,
            ]);
            $role->syncPermissions(['settings', 'settings.platforms.view']);

            return $role;
        });

        /** @var User $limitedUser */
        $limitedUser = User::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $this->acme->id,
            'name' => 'No Analytics User',
            'email' => 'noanalytics@acme.test',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => Carbon::now('UTC'),
            'is_platform_admin' => false,
            'status' => 'active',
        ]);

        app(TenantContext::class)->runInTenant((int) $this->acme->id, static function () use ($limitedUser, $limitedRole): void {
            $limitedUser->syncRoles([$limitedRole->name]);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (array_keys($endpoints) as $uri) {
            $this->getAs($limitedUser, $uri)
                ->assertStatus(403)
                ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        // 4. Granular permission: dashboard-only user succeeds on /dashboard/* and gets 40301 on /analytics/*
        $dashOnlyRole = app(TenantContext::class)->runInTenant((int) $this->acme->id, function (): Role {
            /** @var Role $role */
            $role = Role::query()->create([
                'tenant_id' => $this->acme->id,
                'name' => 'dashboard_only_role',
                'guard_name' => 'web',
                'display_name' => 'Dashboard Only Role',
                'is_system' => false,
            ]);
            $role->syncPermissions(['dashboard.view']);

            return $role;
        });

        app(TenantContext::class)->runInTenant((int) $this->acme->id, static function () use ($limitedUser, $dashOnlyRole): void {
            $limitedUser->syncRoles([$dashOnlyRole->name]);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($endpoints as $uri => $perm) {
            if ($perm === 'dashboard.view') {
                $this->getAs($limitedUser, $uri)->assertStatus(200)->assertJsonPath('code', ApiResponse::CODE_OK);
            } else {
                $this->getAs($limitedUser, $uri)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            }
        }
    }

    public function test_validation_errors_and_missing_superadmin_tenant_header_return_code_40001(): void
    {
        $headers = $this->authHeaders($this->acmeAdmin);

        $invalidRequests = [
            '/api/v1/dashboard/kpi?attribution_window=7d',
            '/api/v1/dashboard/kpi?display_currency=US',
            '/api/v1/dashboard/kpi?display_currency=ZZZ',
            '/api/v1/dashboard/kpi?date_from=not-a-date',
            '/api/v1/dashboard/kpi?date_from=2026-12-01&date_to=2026-11-01',
            '/api/v1/dashboard/kpi?account_type=invalid_type',
            '/api/v1/dashboard/trends?granularity=hour',
            '/api/v1/dashboard/trends?compare=maybe',
            '/api/v1/analytics/drilldown?level=invalid_level',
            '/api/v1/analytics/drilldown?level=campaign&sort_by=hacked_column',
            '/api/v1/analytics/drilldown?level=campaign&sort_dir=sideways',
            '/api/v1/analytics/drilldown?level=campaign&per_page=500',
            '/api/v1/analytics/quadrant?entity_type=search_term',
            '/api/v1/analytics/quadrant?mode=invalid_mode',
            '/api/v1/analytics/quadrant?x_benchmark=-10',
            '/api/v1/analytics/quadrant?limit=500',
            '/api/v1/analytics/placements?campaign_type=invalid',
            '/api/v1/analytics/funnel?targeting_type=invalid',
        ];

        foreach ($invalidRequests as $uri) {
            $resp = $this->getJson($uri, $headers);
            $resp->assertStatus(422)
                ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);
        }

        // Superadmin without X-Tenant-Id gets 400 with code 40001 across all 6 endpoints
        foreach ([
            '/api/v1/dashboard/kpi',
            '/api/v1/dashboard/trends',
            '/api/v1/analytics/drilldown',
            '/api/v1/analytics/placements',
            '/api/v1/analytics/quadrant',
            '/api/v1/analytics/funnel',
        ] as $uri) {
            $this->getAs($this->superAdmin, $uri)
                ->assertStatus(400)
                ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);
        }

        // Confirm valid campaign filter still returns 200 with positive metrics
        $cmpKpiResp = $this->getAs(
            $this->acmeAdmin,
            "/api/v1/dashboard/kpi?campaign_id={$this->cmp1001->id}&ad_account_id={$this->acc1001->id}",
        )->assertStatus(200);
        $this->assertSame(1, bccomp((string) $cmpKpiResp->json('data.current.spend'), '0.00', 2));

        $this->getAs($this->acmeAdmin, "/api/v1/analytics/drilldown?level=account&ad_account_id={$this->acc1003->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1);
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function getAs(User $user, string $uri, ?int $tenantId = null, array $extraHeaders = []): TestResponse
    {
        return $this->getJson($uri, [
            ...$this->authHeaders($user, $tenantId),
            ...$extraHeaders,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user, ?int $tenantId = null): array
    {
        app('auth')->forgetGuards();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('phase3-dashboard-analytics-test')->plainTextToken;
        }

        $headers = [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];

        if ($tenantId !== null) {
            $headers['X-Tenant-Id'] = (string) $tenantId;
        }

        return $headers;
    }
}
