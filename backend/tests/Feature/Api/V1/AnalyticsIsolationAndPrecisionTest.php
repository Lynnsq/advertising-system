<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantRoleProvisioner;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdDailyMetric;
use App\Models\AdGroup;
use App\Models\AdPlacementDailyMetric;
use App\Models\AdPlatform;
use App\Models\DataPermissionScope;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\StoreDailySale;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AnalyticsIsolationAndPrecisionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private AdPlatform $walmart;

    private User $superAdmin;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    private Store $wmUs3p;

    private Store $wmUs1p;

    private Store $wmCa3p;

    private Store $novaStore;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

    private AdAccount $acc1003;

    private AdAccount $acc1004;

    private AdAccount $novaAcc2001;

    private AdCampaign $cmp1001;

    private AdCampaign $cmp1002;

    private AdCampaign $cmp1003;

    private AdCampaign $novaCampaign;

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
        app(CurrencyConverter::class)->clearCache();

        $this->acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $this->nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();
        $this->walmart = AdPlatform::query()->where('code', 'walmart_connect')->firstOrFail();

        $this->superAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'superadmin@adops.test')->firstOrFail();
        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        $this->novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();

        $this->wmUs3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-3P-01')->firstOrFail();
        $this->wmUs1p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-1P-01')->firstOrFail();
        $this->wmCa3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-CA-3P-01')->firstOrFail();
        $this->novaStore = Store::withoutGlobalScopes()->where('tenant_id', $this->nova->id)->where('code', 'NOVA-US-3P-01')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();
        $this->acc1004 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1004')->firstOrFail();
        $this->novaAcc2001 = AdAccount::withoutGlobalScopes()->where('external_id', 'NOVA-ACC-2001')->firstOrFail();

        $this->cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $this->cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $this->cmp1003 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();
        $this->novaCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-NOVA-2001')->firstOrFail();
    }

    public function test_cross_tenant_isolation_and_superadmin_tenant_switching_across_all_six_endpoints(): void
    {
        // Acme admin attempting X-Tenant-Id spoofing gets 40301 on all 6 endpoints
        foreach ([
            '/api/v1/dashboard/kpi',
            '/api/v1/dashboard/trends',
            '/api/v1/analytics/drilldown',
            '/api/v1/analytics/placements',
            '/api/v1/analytics/quadrant',
            '/api/v1/analytics/funnel',
        ] as $uri) {
            $this->getAs($this->acmeAdmin, $uri, (int) $this->nova->id)
                ->assertStatus(403)
                ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        // Acme admin passing Nova store/account/campaign filters gets strictly zeros / empty items (zero leak)
        $spoofSuffix = "store_id={$this->novaStore->id}&ad_account_id={$this->novaAcc2001->id}&campaign_id={$this->novaCampaign->id}";
        $this->getAs($this->acmeAdmin, "/api/v1/dashboard/kpi?{$spoofSuffix}")
            ->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 0)
            ->assertJsonPath('data.scope_summary.stores_count', 0)
            ->assertJsonPath('data.current.spend', '0.00')
            ->assertJsonPath('data.current.sales', '0.00')
            ->assertJsonPath('data.current.store_total_sales', '0.00');

        $this->getAs($this->acmeAdmin, "/api/v1/dashboard/trends?{$spoofSuffix}")
            ->assertStatus(200)
            ->assertJsonPath('data.totals.spend', '0.00')
            ->assertJsonPath('data.annotations', []);

        $this->getAs($this->acmeAdmin, "/api/v1/analytics/drilldown?level=campaign&{$spoofSuffix}")
            ->assertStatus(200)
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.summary.spend', '0.00');

        $this->getAs($this->acmeAdmin, "/api/v1/analytics/placements?{$spoofSuffix}")
            ->assertStatus(200)
            ->assertJsonPath('data.summary.spend', '0.00')
            ->assertJsonPath('data.summary.sales', '0.00');

        $this->getAs($this->acmeAdmin, "/api/v1/analytics/quadrant?{$spoofSuffix}")
            ->assertStatus(200)
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.quadrant_counts.total', 0);

        $this->getAs($this->acmeAdmin, "/api/v1/analytics/funnel?{$spoofSuffix}")
            ->assertStatus(200)
            ->assertJsonPath('data.totals.impressions', 0)
            ->assertJsonPath('data.totals.spend', '0.00');

        // Acme drilldown never contains Nova accounts, Nova stores, or Nova annotations
        $acmeAccountsDrill = $this->getAs($this->acmeAdmin, '/api/v1/analytics/drilldown?level=account')->assertStatus(200);
        $acmeAccountCodes = collect((array) $acmeAccountsDrill->json('data.items'))->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['WM-ACC-1001', 'WM-ACC-1002', 'WM-ACC-1003', 'WM-ACC-1004'], $acmeAccountCodes);

        $acmeTrends = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month')->assertStatus(200);
        $acmeAnnoAccIds = collect((array) $acmeTrends->json('data.annotations'))->pluck('account_id')->unique()->all();
        $this->assertNotContains($this->novaAcc2001->id, $acmeAnnoAccIds);

        // Nova admin sees ONLY Nova accounts/stores/annotations
        $novaKpi = $this->getAs($this->novaAdmin, '/api/v1/dashboard/kpi')
            ->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 2)
            ->assertJsonPath('data.scope_summary.stores_count', 2);

        $novaAccountsDrill = $this->getAs($this->novaAdmin, '/api/v1/analytics/drilldown?level=account')->assertStatus(200);
        $novaAccountCodes = collect((array) $novaAccountsDrill->json('data.items'))->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['NOVA-ACC-2001', 'NOVA-ACC-2002'], $novaAccountCodes);

        $novaTrends = $this->getAs($this->novaAdmin, '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month')->assertStatus(200);
        $this->assertCount(8, (array) $novaTrends->json('data.annotations'));

        // Superadmin switching between Acme and Nova matches each tenant's admin exactly
        $acmeKpi = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/kpi')->assertStatus(200);
        $this->getAs($this->superAdmin, '/api/v1/dashboard/kpi', (int) $this->acme->id)
            ->assertStatus(200)
            ->assertHeader('X-Tenant-Id', (string) $this->acme->id)
            ->assertJsonPath('data.scope_summary.accounts_count', 4)
            ->assertJsonPath('data.current.spend', $acmeKpi->json('data.current.spend'))
            ->assertJsonPath('data.current.store_total_sales', $acmeKpi->json('data.current.store_total_sales'));

        $this->getAs($this->superAdmin, '/api/v1/dashboard/kpi', (int) $this->nova->id)
            ->assertStatus(200)
            ->assertHeader('X-Tenant-Id', (string) $this->nova->id)
            ->assertJsonPath('data.scope_summary.accounts_count', 2)
            ->assertJsonPath('data.current.spend', $novaKpi->json('data.current.spend'))
            ->assertJsonPath('data.current.store_total_sales', $novaKpi->json('data.current.store_total_sales'));

        foreach ([
            '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month',
            '/api/v1/analytics/drilldown?level=account',
            '/api/v1/analytics/placements',
            '/api/v1/analytics/quadrant?entity_type=campaign',
            '/api/v1/analytics/funnel',
        ] as $uri) {
            $this->getAs($this->superAdmin, $uri, (int) $this->nova->id)
                ->assertStatus(200)
                ->assertHeader('X-Tenant-Id', (string) $this->nova->id);
        }
    }

    public function test_account_and_store_ad_data_scope_isolation_across_all_six_endpoints(): void
    {
        // 1. Account-scoped operator (WM-ACC-1001 & WM-US-3P-01 only)
        $adminAcc1001Kpi = $this->getAs($this->acmeAdmin, "/api/v1/dashboard/kpi?ad_account_id={$this->acc1001->id}")->assertStatus(200);
        $opKpi = $this->getAs($this->acmeOperator, '/api/v1/dashboard/kpi')->assertStatus(200);

        $opKpi->assertJsonPath('data.scope_summary.accounts_count', 1)
            ->assertJsonPath('data.scope_summary.stores_count', 1)
            ->assertJsonPath('data.current.spend', $adminAcc1001Kpi->json('data.current.spend'))
            ->assertJsonPath('data.current.sales', $adminAcc1001Kpi->json('data.current.sales'))
            ->assertJsonPath('data.current.store_total_sales', $adminAcc1001Kpi->json('data.current.store_total_sales'));

        $opTrends = $this->getAs($this->acmeOperator, '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month')->assertStatus(200);
        $opAnnotations = (array) $opTrends->json('data.annotations');
        $this->assertCount(7, $opAnnotations);
        foreach ($opAnnotations as $anno) {
            $this->assertSame($this->acc1001->id, (int) $anno['account_id']);
        }

        $opAccountDrill = $this->getAs($this->acmeOperator, '/api/v1/analytics/drilldown?level=account')->assertStatus(200);
        $this->assertSame(1, (int) $opAccountDrill->json('data.pagination.total'));
        $this->assertSame('WM-ACC-1001', $opAccountDrill->json('data.items.0.code'));

        $opCmpDrill = $this->getAs($this->acmeOperator, '/api/v1/analytics/drilldown?level=campaign')->assertStatus(200);
        $this->assertSame(4, (int) $opCmpDrill->json('data.pagination.total'));

        $adminAcc1001Placements = $this->getAs($this->acmeAdmin, "/api/v1/analytics/placements?ad_account_id={$this->acc1001->id}")->assertStatus(200);
        $opPlacements = $this->getAs($this->acmeOperator, '/api/v1/analytics/placements')->assertStatus(200);
        $this->assertSame($adminAcc1001Placements->json('data.summary.spend'), $opPlacements->json('data.summary.spend'));
        $this->assertSame($adminAcc1001Placements->json('data.summary.sales'), $opPlacements->json('data.summary.sales'));

        $opQuadrant = $this->getAs($this->acmeOperator, '/api/v1/analytics/quadrant?entity_type=campaign')->assertStatus(200);
        $this->assertSame(4, (int) $opQuadrant->json('data.quadrant_counts.total'));

        $adminAcc1001Funnel = $this->getAs($this->acmeAdmin, "/api/v1/analytics/funnel?ad_account_id={$this->acc1001->id}")->assertStatus(200);
        $opFunnel = $this->getAs($this->acmeOperator, '/api/v1/analytics/funnel')->assertStatus(200);
        $this->assertSame($adminAcc1001Funnel->json('data.totals.orders'), $opFunnel->json('data.totals.orders'));
        $this->assertSame($adminAcc1001Funnel->json('data.totals.spend'), $opFunnel->json('data.totals.spend'));

        // Operator filtering by out-of-scope account gets zeros / empty sets
        $this->getAs($this->acmeOperator, "/api/v1/dashboard/kpi?ad_account_id={$this->acc1002->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 0)
            ->assertJsonPath('data.current.spend', '0.00');
        $this->getAs($this->acmeOperator, "/api/v1/analytics/drilldown?level=campaign&ad_account_id={$this->acc1003->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.items', []);

        // 2. Store-scoped analyst (WM-US-3P-01 & WM-US-1P-01 only -> 3 US accounts, 2 US stores, never CA)
        $analystKpi = $this->getAs($this->acmeAnalyst, '/api/v1/dashboard/kpi')
            ->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 3)
            ->assertJsonPath('data.scope_summary.stores_count', 2);

        $adminUsKpi = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/kpi?marketplace=US')->assertStatus(200);
        $this->assertSame($adminUsKpi->json('data.current.spend'), $analystKpi->json('data.current.spend'));
        $this->assertSame($adminUsKpi->json('data.current.store_total_sales'), $analystKpi->json('data.current.store_total_sales'));

        $analystTrends = $this->getAs($this->acmeAnalyst, '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month')->assertStatus(200);
        $this->assertCount(16, (array) $analystTrends->json('data.annotations'));
        $analystAnnoAccIds = collect((array) $analystTrends->json('data.annotations'))->pluck('account_id')->unique()->all();
        $this->assertNotContains($this->acc1004->id, $analystAnnoAccIds);

        $analystStores = $this->getAs($this->acmeAnalyst, '/api/v1/analytics/drilldown?level=store')->assertStatus(200);
        $analystStoreCodes = collect((array) $analystStores->json('data.items'))->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['WM-US-3P-01', 'WM-US-1P-01'], $analystStoreCodes);

        $analystPlacements = $this->getAs($this->acmeAnalyst, '/api/v1/analytics/placements')->assertStatus(200);
        $adminUsPlacements = $this->getAs($this->acmeAdmin, '/api/v1/analytics/placements?marketplace=US')->assertStatus(200);
        $this->assertSame($adminUsPlacements->json('data.summary.spend'), $analystPlacements->json('data.summary.spend'));

        $analystQuadrant = $this->getAs($this->acmeAnalyst, '/api/v1/analytics/quadrant?entity_type=campaign')->assertStatus(200);
        $this->assertSame(9, (int) $analystQuadrant->json('data.quadrant_counts.total'));

        $analystFunnel = $this->getAs($this->acmeAnalyst, '/api/v1/analytics/funnel')->assertStatus(200);
        $adminUsFunnel = $this->getAs($this->acmeAdmin, '/api/v1/analytics/funnel?marketplace=US')->assertStatus(200);
        $this->assertSame($adminUsFunnel->json('data.totals.sales'), $analystFunnel->json('data.totals.sales'));

        // Analyst requesting out-of-scope CA store gets zeros / empty sets
        $this->getAs($this->acmeAnalyst, "/api/v1/dashboard/kpi?store_id={$this->wmCa3p->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 0)
            ->assertJsonPath('data.current.spend', '0.00');
    }

    public function test_campaign_scoped_user_isolation_across_all_six_endpoints_and_annotations(): void
    {
        $campaignUser = $this->createAcmeAnalystUser('campaign-scoped@acme.test', 'Campaign Scoped Analyst');

        // Restrict strictly to CMP-ACME-1001 only (without setting store_ids or ad_account_ids)
        DataPermissionScope::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $this->acme->id,
            'subject_type' => 'user',
            'subject_id' => $campaignUser->id,
            'scope_mode' => 'custom',
            'platform_ids' => null,
            'store_ids' => null,
            'ad_account_ids' => null,
            'sku_list' => null,
            'campaign_ids' => [$this->cmp1001->id],
        ]);

        // Baseline: admin filtered by CMP-ACME-1001 vs full WM-ACC-1001
        $adminCmpKpi = $this->getAs($this->acmeAdmin, "/api/v1/dashboard/kpi?campaign_id={$this->cmp1001->id}")->assertStatus(200);
        $adminAccKpi = $this->getAs($this->acmeAdmin, "/api/v1/dashboard/kpi?ad_account_id={$this->acc1001->id}")->assertStatus(200);

        // 1. /dashboard/kpi matches CMP-ACME-1001 ONLY (strictly less spend than full WM-ACC-1001)
        $cmpKpi = $this->getAs($campaignUser, '/api/v1/dashboard/kpi')->assertStatus(200);
        $cmpKpi->assertJsonPath('data.scope_summary.accounts_count', 1)
            ->assertJsonPath('data.scope_summary.stores_count', 1)
            ->assertJsonPath('data.current.spend', $adminCmpKpi->json('data.current.spend'))
            ->assertJsonPath('data.current.sales', $adminCmpKpi->json('data.current.sales'))
            ->assertJsonPath('data.current.impressions', $adminCmpKpi->json('data.current.impressions'))
            ->assertJsonPath('data.current.orders', $adminCmpKpi->json('data.current.orders'));
        $this->assertSame(-1, bccomp((string) $cmpKpi->json('data.current.spend'), (string) $adminAccKpi->json('data.current.spend'), 2));

        // 2. /dashboard/trends: totals + series + annotations ONLY for CMP-ACME-1001 & its children
        $adminCmpTrends = $this->getAs(
            $this->acmeAdmin,
            "/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month&campaign_id={$this->cmp1001->id}",
        )->assertStatus(200);
        $cmpTrends = $this->getAs(
            $campaignUser,
            '/api/v1/dashboard/trends?date_from=2026-09-08&date_to=2026-12-06&granularity=month',
        )->assertStatus(200);

        $this->assertSame($adminCmpTrends->json('data.totals.spend'), $cmpTrends->json('data.totals.spend'));
        $this->assertSame($adminCmpTrends->json('data.series'), $cmpTrends->json('data.series'));

        // WM-ACC-1001 has 6 annotations total, but ONLY 3 belong to CMP-ACME-1001 (seed-anno-03, seed-anno-04, seed-anno-05)
        $cmpAnnotations = (array) $cmpTrends->json('data.annotations');
        $this->assertCount(3, $cmpAnnotations);
        $annoTitles = collect($cmpAnnotations)->pluck('title')->all();
        $this->assertContains('Auto-harvested high-ROAS search term from SP Auto', $annoTitles);
        $this->assertContains('Humidifier 4L out of stock; auto-paused item', $annoTitles);
        $this->assertContains('Cyber week promotional price adjustment ($54.99 -> $49.99)', $annoTitles);
        // Must NOT include annotations from sibling campaigns CMP-ACME-1002 or CMP-ACME-1003 in same account
        $this->assertNotContains('Increased SP Manual daily budget ($140 -> $180)', $annoTitles);
        $this->assertNotContains('SB budget sync failed with upstream 429 rate limit', $annoTitles);

        // 3. /analytics/drilldown across account, campaign, ad_group, keyword
        $cmpDrillAccount = $this->getAs($campaignUser, '/api/v1/analytics/drilldown?level=account')->assertStatus(200);
        $this->assertSame(1, (int) $cmpDrillAccount->json('data.pagination.total'));
        $this->assertSame($adminCmpKpi->json('data.current.spend'), $cmpDrillAccount->json('data.items.0.metrics.spend'));

        $cmpDrillCampaign = $this->getAs($campaignUser, '/api/v1/analytics/drilldown?level=campaign')->assertStatus(200);
        $this->assertSame(1, (int) $cmpDrillCampaign->json('data.pagination.total'));
        $this->assertSame('CMP-ACME-1001', $cmpDrillCampaign->json('data.items.0.code'));

        $cmpDrillGroup = $this->getAs($campaignUser, '/api/v1/analytics/drilldown?level=ad_group')->assertStatus(200);
        $this->assertSame(2, (int) $cmpDrillGroup->json('data.pagination.total'));
        $this->assertEqualsCanonicalizing(
            ['AG-ACME-1001A', 'AG-ACME-1001B'],
            collect((array) $cmpDrillGroup->json('data.items'))->pluck('code')->all(),
        );

        // CMP-ACME-1001 is SP Auto with 0 keywords -> keyword drilldown must be empty (no sibling keywords leaked)
        $this->getAs($campaignUser, '/api/v1/analytics/drilldown?level=keyword')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 0)
            ->assertJsonPath('data.items', []);

        // 4. /analytics/placements matches CMP-ACME-1001 placements only
        $adminCmpPlacements = $this->getAs($this->acmeAdmin, "/api/v1/analytics/placements?campaign_id={$this->cmp1001->id}")->assertStatus(200);
        $cmpPlacements = $this->getAs($campaignUser, '/api/v1/analytics/placements')->assertStatus(200);
        $this->assertSame($adminCmpPlacements->json('data.summary.spend'), $cmpPlacements->json('data.summary.spend'));
        $this->assertSame($adminCmpPlacements->json('data.summary.sales'), $cmpPlacements->json('data.summary.sales'));

        // 5. /analytics/quadrant matches CMP-ACME-1001 only (1 campaign, 2 ad_groups, 1 account with campaign-restricted spend)
        $cmpQuadCampaign = $this->getAs($campaignUser, '/api/v1/analytics/quadrant?entity_type=campaign')->assertStatus(200);
        $this->assertSame(1, (int) $cmpQuadCampaign->json('data.quadrant_counts.total'));
        $this->assertSame('CMP-ACME-1001', $cmpQuadCampaign->json('data.items.0.code'));

        $cmpQuadAccount = $this->getAs($campaignUser, '/api/v1/analytics/quadrant?entity_type=account')->assertStatus(200);
        $this->assertSame(1, (int) $cmpQuadAccount->json('data.quadrant_counts.total'));
        $this->assertSame($adminCmpKpi->json('data.current.spend'), $cmpQuadAccount->json('data.items.0.metrics.spend'));

        // 6. /analytics/funnel matches CMP-ACME-1001 only
        $adminCmpFunnel = $this->getAs($this->acmeAdmin, "/api/v1/analytics/funnel?campaign_id={$this->cmp1001->id}")->assertStatus(200);
        $cmpFunnel = $this->getAs($campaignUser, '/api/v1/analytics/funnel')->assertStatus(200);
        $this->assertSame($adminCmpFunnel->json('data.totals.spend'), $cmpFunnel->json('data.totals.spend'));
        $this->assertSame($adminCmpFunnel->json('data.totals.orders'), $cmpFunnel->json('data.totals.orders'));

        // Requesting sibling campaign CMP-ACME-1002 or CMP-ACME-1003 returns empty/zeros
        foreach ([$this->cmp1002->id, $this->cmp1003->id] as $forbiddenCmpId) {
            $this->getAs($campaignUser, "/api/v1/dashboard/kpi?campaign_id={$forbiddenCmpId}")
                ->assertStatus(200)
                ->assertJsonPath('data.scope_summary.accounts_count', 0)
                ->assertJsonPath('data.current.spend', '0.00');
            $this->getAs($campaignUser, "/api/v1/analytics/placements?campaign_id={$forbiddenCmpId}")
                ->assertStatus(200)
                ->assertJsonPath('data.summary.spend', '0.00');
        }
    }

    public function test_empty_custom_data_scope_returns_zeros_and_empty_sets_without_leaks(): void
    {
        $emptyUser = $this->createAcmeAnalystUser('empty-scope@acme.test', 'Empty Scope User');

        DataPermissionScope::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $this->acme->id,
            'subject_type' => 'user',
            'subject_id' => $emptyUser->id,
            'scope_mode' => 'custom',
            'platform_ids' => [],
            'store_ids' => [],
            'ad_account_ids' => [],
            'sku_list' => [],
            'campaign_ids' => [],
        ]);

        $headers = $this->authHeaders($emptyUser);

        $this->getJson('/api/v1/dashboard/kpi', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.scope_summary.accounts_count', 0)
            ->assertJsonPath('data.scope_summary.stores_count', 0)
            ->assertJsonPath('data.current.impressions', 0)
            ->assertJsonPath('data.current.spend', '0.00')
            ->assertJsonPath('data.current.sales', '0.00')
            ->assertJsonPath('data.current.store_total_sales', '0.00');

        $this->getJson('/api/v1/dashboard/trends?date_from=2026-11-25&date_to=2026-12-06&granularity=day&compare=true', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.totals.spend', '0.00')
            ->assertJsonPath('data.annotations', [])
            ->assertJsonCount(12, 'data.series');

        $this->getJson('/api/v1/analytics/drilldown?level=campaign', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.pagination.total', 0)
            ->assertJsonPath('data.summary.spend', '0.00');

        $this->getJson('/api/v1/analytics/placements', $headers)
            ->assertStatus(200)
            ->assertJsonCount(15, 'data.cells')
            ->assertJsonPath('data.summary.spend', '0.00')
            ->assertJsonPath('data.summary.sales', '0.00');

        $this->getJson('/api/v1/analytics/quadrant?entity_type=campaign', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.quadrant_counts.total', 0);

        $this->getJson('/api/v1/analytics/funnel', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.totals.impressions', 0)
            ->assertJsonPath('data.totals.spend', '0.00')
            ->assertJsonPath('data.conversions.aov', '0.00');
    }

    public function test_bcmath_multi_currency_precision_and_tacos_non_double_counting(): void
    {
        $calc = app(MetricsCalculator::class);

        // Construct isolated precision tenant with:
        // - ST-SHARED (USD): shared by TWO ad accounts ACC-USD (USD) + ACC-CAD (CAD)
        // - ST-MX (MXN): used by ONE ad account ACC-MX (MXN)
        // Global rates: USD->CAD=1.3850, USD->MXN=20.1500, CAD->USD=0.7220, MXN->USD=0.0496
        $precisionTenant = Tenant::query()->create([
            'code' => 'precision_test_tenant',
            'name' => 'Precision Test Tenant',
            'status' => 'active',
            'default_currency' => 'USD',
            'default_timezone' => 'America/Los_Angeles',
        ]);
        app(TenantRoleProvisioner::class)->provisionDefaults($precisionTenant);

        /** @var User $precisionAdmin */
        $precisionAdmin = User::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $precisionTenant->id,
            'name' => 'Precision Admin',
            'email' => 'admin@precision.test',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => Carbon::now('UTC'),
            'is_platform_admin' => false,
            'status' => 'active',
        ]);
        app(TenantContext::class)->runInTenant((int) $precisionTenant->id, static function () use ($precisionAdmin): void {
            $precisionAdmin->syncRoles(['tenant_admin']);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $storeShared = Store::withoutGlobalScopes()->create([
            'tenant_id' => $precisionTenant->id,
            'platform_id' => $this->walmart->id,
            'code' => 'PR-SHARED-US',
            'name' => 'Precision Shared US Store',
            'marketplace' => 'US',
            'seller_type' => '3p_seller',
            'currency' => 'USD',
            'timezone' => 'America/Los_Angeles',
            'status' => 'active',
        ]);

        $storeMx = Store::withoutGlobalScopes()->create([
            'tenant_id' => $precisionTenant->id,
            'platform_id' => $this->walmart->id,
            'code' => 'PR-MX-01',
            'name' => 'Precision MX Store',
            'marketplace' => 'MX',
            'seller_type' => '3p_seller',
            'currency' => 'MXN',
            'timezone' => 'America/Los_Angeles',
            'status' => 'active',
        ]);

        $accUsd = AdAccount::withoutGlobalScopes()->create([
            'tenant_id' => $precisionTenant->id,
            'platform_id' => $this->walmart->id,
            'store_id' => $storeShared->id,
            'external_id' => 'PR-ACC-USD',
            'name' => 'Precision Account USD',
            'account_type' => '3p_seller',
            'brand' => 'Brand A',
            'product_line' => 'Line A',
            'owner_user_id' => $precisionAdmin->id,
            'marketplace' => 'US',
            'currency' => 'USD',
            'timezone' => 'America/Los_Angeles',
            'status' => 'active',
        ]);

        $accCad = AdAccount::withoutGlobalScopes()->create([
            'tenant_id' => $precisionTenant->id,
            'platform_id' => $this->walmart->id,
            'store_id' => $storeShared->id,
            'external_id' => 'PR-ACC-CAD',
            'name' => 'Precision Account CAD',
            'account_type' => '3p_seller',
            'brand' => 'Brand B',
            'product_line' => 'Line B',
            'owner_user_id' => $precisionAdmin->id,
            'marketplace' => 'US',
            'currency' => 'CAD',
            'timezone' => 'America/Los_Angeles',
            'status' => 'active',
        ]);

        $accMx = AdAccount::withoutGlobalScopes()->create([
            'tenant_id' => $precisionTenant->id,
            'platform_id' => $this->walmart->id,
            'store_id' => $storeMx->id,
            'external_id' => 'PR-ACC-MXN',
            'name' => 'Precision Account MXN',
            'account_type' => '3p_seller',
            'brand' => 'Brand C',
            'product_line' => 'Line C',
            'owner_user_id' => $precisionAdmin->id,
            'marketplace' => 'MX',
            'currency' => 'MXN',
            'timezone' => 'America/Los_Angeles',
            'status' => 'active',
        ]);

        $cmpUsd = $this->createSimpleCampaign($precisionTenant, $accUsd, 'PR-CMP-USD');
        $cmpCad = $this->createSimpleCampaign($precisionTenant, $accCad, 'PR-CMP-CAD');
        $cmpMx = $this->createSimpleCampaign($precisionTenant, $accMx, 'PR-CMP-MXN');

        $metricDate = '2026-12-20';

        // Store sales: ST-SHARED = $1000.00 USD (shared by 2 accounts -> MUST count ONCE!), ST-MX = 5000.00 MXN (= $248.00 USD)
        StoreDailySale::withoutGlobalScopes()->create([
            'tenant_id' => $precisionTenant->id,
            'store_id' => $storeShared->id,
            'metric_date' => $metricDate,
            'currency' => 'USD',
            'total_sales' => '1000.00',
            'total_orders' => 25,
            'organic_sales' => '400.00',
        ]);
        StoreDailySale::withoutGlobalScopes()->create([
            'tenant_id' => $precisionTenant->id,
            'store_id' => $storeMx->id,
            'metric_date' => $metricDate,
            'currency' => 'MXN',
            'total_sales' => '5000.00',
            'total_orders' => 15,
            'organic_sales' => '2000.00',
        ]);

        // Account & Campaign metrics:
        // ACC-USD: spend 40.00, adv 120.00, other 30.00 (sales 150.00), imp 1000, clicks 50, orders 5, units 7
        // ACC-CAD: spend 100.00 CAD (= 72.20 USD), adv 300.00 CAD (= 216.60 USD), other 100.00 CAD (= 72.20 USD), imp 2000, clicks 80, orders 10, units 12
        // ACC-MXN: spend 500.00 MXN (= 24.80 USD), adv 1000.00 MXN (= 49.60 USD), other 500.00 MXN (= 24.80 USD), imp 1000, clicks 20, orders 3, units 4
        $metricSpecs = [
            [$accUsd, $cmpUsd, 'USD', 1000, 50, '40.00', '120.00', '30.00', '150.00', 5, 7],
            [$accCad, $cmpCad, 'CAD', 2000, 80, '100.00', '300.00', '100.00', '400.00', 10, 12],
            [$accMx, $cmpMx, 'MXN', 1000, 20, '500.00', '1000.00', '500.00', '1500.00', 3, 4],
        ];

        foreach ($metricSpecs as [$acc, $cmp, $curr, $imp, $clk, $spend, $adv, $other, $sales, $ord, $units]) {
            foreach ([['account', $acc->id], ['campaign', $cmp->id]] as [$entityType, $entityId]) {
                AdDailyMetric::withoutGlobalScopes()->create([
                    'tenant_id' => $precisionTenant->id,
                    'platform_id' => $this->walmart->id,
                    'account_id' => $acc->id,
                    'metric_date' => $metricDate,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'currency' => $curr,
                    'impressions' => $imp,
                    'clicks' => $clk,
                    'spend' => $spend,
                    'advertised_sales_3d' => $adv,
                    'other_sales_3d' => $other,
                    'sales_3d' => $sales,
                    'orders_3d' => $ord,
                    'units_3d' => $units,
                    'advertised_sales_14d' => $adv,
                    'other_sales_14d' => $other,
                    'sales_14d' => $sales,
                    'orders_14d' => $ord,
                    'units_14d' => $units,
                    'advertised_sales_30d' => $adv,
                    'other_sales_30d' => $other,
                    'sales_30d' => $sales,
                    'orders_30d' => $ord,
                    'units_30d' => $units,
                ]);
            }

            AdPlacementDailyMetric::withoutGlobalScopes()->create([
                'tenant_id' => $precisionTenant->id,
                'account_id' => $acc->id,
                'campaign_id' => $cmp->id,
                'metric_date' => $metricDate,
                'placement_type' => 'search_ingrid',
                'device_type' => 'mobile',
                'currency' => $curr,
                'impressions' => $imp,
                'clicks' => $clk,
                'spend' => $spend,
                'advertised_sales_3d' => $adv,
                'other_sales_3d' => $other,
                'sales_3d' => $sales,
                'orders_3d' => $ord,
                'advertised_sales_14d' => $adv,
                'other_sales_14d' => $other,
                'sales_14d' => $sales,
                'orders_14d' => $ord,
                'advertised_sales_30d' => $adv,
                'other_sales_30d' => $other,
                'sales_30d' => $sales,
                'orders_30d' => $ord,
            ]);
        }

        $headers = $this->authHeaders($precisionAdmin);

        // Expected USD totals:
        // spend = 40.00 + 72.20 + 24.80 = 137.00
        // adv   = 120.00 + 216.60 + 49.60 = 386.20
        // other = 30.00 + 72.20 + 24.80 = 127.00
        // sales = 513.20
        // store_total_sales = 1000.00 + 248.00 = 1248.00 (ST-SHARED counted ONCE!)
        // organic_sales     = 400.00 + 99.20   = 499.20
        // roas  = 513.20 / 137.00 = 3.7460
        // acos  = (137.00 * 100) / 513.20 = 26.70
        // tacos = (137.00 * 100) / 1248.00 = 10.98
        // ctr   = (150 * 100) / 4000 = 3.75
        // cpc   = 137.00 / 150 = 0.9133
        // cvr   = (18 * 100) / 150 = 12.00
        $usdKpi = $this->getJson("/api/v1/dashboard/kpi?date_from={$metricDate}&date_to={$metricDate}&display_currency=USD", $headers);
        $usdKpi->assertStatus(200)
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.scope_summary.accounts_count', 3)
            ->assertJsonPath('data.scope_summary.stores_count', 2)
            ->assertJsonPath('data.current.impressions', 4000)
            ->assertJsonPath('data.current.clicks', 150)
            ->assertJsonPath('data.current.orders', 18)
            ->assertJsonPath('data.current.units', 23)
            ->assertJsonPath('data.current.spend', '137.00')
            ->assertJsonPath('data.current.advertised_sales', '386.20')
            ->assertJsonPath('data.current.other_sales', '127.00')
            ->assertJsonPath('data.current.sales', '513.20')
            ->assertJsonPath('data.current.store_total_sales', '1248.00')
            ->assertJsonPath('data.current.organic_sales', '499.20')
            ->assertJsonPath('data.current.roas', '3.7460')
            ->assertJsonPath('data.current.acos', '26.70')
            ->assertJsonPath('data.current.tacos', '10.98')
            ->assertJsonPath('data.current.ctr', '3.75')
            ->assertJsonPath('data.current.cpc', '0.9133')
            ->assertJsonPath('data.current.cvr', '12.00');

        // Verify TACoS non-double-counting at store & platform drilldown levels (when 2 accounts share 1 store)
        $storeDrill = $this->getJson(
            "/api/v1/analytics/drilldown?level=store&date_from={$metricDate}&date_to={$metricDate}&display_currency=USD",
            $headers,
        )->assertStatus(200);
        $sharedStoreRow = collect((array) $storeDrill->json('data.items'))->firstWhere('code', 'PR-SHARED-US');
        $this->assertNotNull($sharedStoreRow);
        // Combined spend for ACC-USD + ACC-CAD = 40.00 + 72.20 = 112.20; ST-SHARED sales = 1000.00 -> TACoS = 11.22%
        $this->assertSame('112.20', $sharedStoreRow['metrics']['spend']);
        $this->assertSame('1000.00', $sharedStoreRow['metrics']['store_total_sales']);
        $this->assertSame('11.22', $sharedStoreRow['metrics']['tacos']);
        $this->assertSame('1248.00', $storeDrill->json('data.summary.store_total_sales'));
        $this->assertSame('10.98', $storeDrill->json('data.summary.tacos'));

        $platformDrill = $this->getJson(
            "/api/v1/analytics/drilldown?level=platform&date_from={$metricDate}&date_to={$metricDate}&display_currency=USD",
            $headers,
        )->assertStatus(200);
        $this->assertSame('1248.00', $platformDrill->json('data.items.0.metrics.store_total_sales'));
        $this->assertSame('10.98', $platformDrill->json('data.items.0.metrics.tacos'));

        // Verify X-Display-Currency header works (CAD) AND display_currency query param (MXN) overrides header
        // CAD conversion via USD pivot:
        // USD 40.00 * 1.3850 = 55.400000
        // CAD 100.00 = 100.000000
        // MXN 500.00 -> USD (500 * 0.0496 = 24.8000000000) -> CAD (24.8000000000 * 1.3850 = 34.348000)
        // Total spend in CAD = 55.40 + 100.00 + 34.348000 = 189.748 -> 189.75
        $cadKpi = $this->getJson(
            "/api/v1/dashboard/kpi?date_from={$metricDate}&date_to={$metricDate}",
            [...$headers, 'X-Display-Currency' => 'CAD'],
        )->assertStatus(200);
        $cadKpi->assertJsonPath('data.currency', 'CAD')
            ->assertJsonPath('data.current.spend', '189.75');

        // Query param MXN overrides X-Display-Currency: CAD header; USD pivot for CAD->USD->MXN:
        // USD 40.00 * 20.1500 = 806.000000
        // CAD 100.00 -> USD (100 * 0.7220 = 72.2000000000) -> MXN (72.20 * 20.1500 = 1454.830000)
        // MXN 500.00 = 500.000000
        // Total spend in MXN = 806.00 + 1454.83 + 500.00 = 2760.83
        $mxnKpi = $this->getJson(
            "/api/v1/dashboard/kpi?date_from={$metricDate}&date_to={$metricDate}&display_currency=MXN",
            [...$headers, 'X-Display-Currency' => 'CAD'],
        )->assertStatus(200);
        $mxnKpi->assertJsonPath('data.currency', 'MXN')
            ->assertJsonPath('data.current.spend', '2760.83');

        // Also check placements & funnel in USD match exact BCMath values
        $this->getJson("/api/v1/analytics/placements?date_from={$metricDate}&date_to={$metricDate}&display_currency=USD", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.summary.spend', '137.00')
            ->assertJsonPath('data.summary.sales', '513.20')
            ->assertJsonPath('data.summary.tacos', '10.98');

        $expectedAov = $calc->divide('513.20', '18', 2);
        $this->getJson("/api/v1/analytics/funnel?date_from={$metricDate}&date_to={$metricDate}&display_currency=USD", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.totals.sales', '513.20')
            ->assertJsonPath('data.conversions.aov', $expectedAov);
    }

    public function test_divide_by_zero_boundaries_and_zero_previous_period_across_all_six_endpoints(): void
    {
        $zeroTenant = Tenant::query()->create([
            'code' => 'zero_boundary_tenant',
            'name' => 'Zero Boundary Tenant',
            'status' => 'active',
            'default_currency' => 'USD',
            'default_timezone' => 'UTC',
        ]);
        app(TenantRoleProvisioner::class)->provisionDefaults($zeroTenant);

        /** @var User $zeroAdmin */
        $zeroAdmin = User::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $zeroTenant->id,
            'name' => 'Zero Admin',
            'email' => 'admin@zeroboundary.test',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => Carbon::now('UTC'),
            'is_platform_admin' => false,
            'status' => 'active',
        ]);
        app(TenantContext::class)->runInTenant((int) $zeroTenant->id, static function () use ($zeroAdmin): void {
            $zeroAdmin->syncRoles(['tenant_admin']);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $store = Store::withoutGlobalScopes()->create([
            'tenant_id' => $zeroTenant->id,
            'platform_id' => $this->walmart->id,
            'code' => 'ZERO-US-01',
            'name' => 'Zero Store',
            'marketplace' => 'US',
            'seller_type' => '3p_seller',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'status' => 'active',
        ]);

        $account = AdAccount::withoutGlobalScopes()->create([
            'tenant_id' => $zeroTenant->id,
            'platform_id' => $this->walmart->id,
            'store_id' => $store->id,
            'external_id' => 'ZERO-ACC-01',
            'name' => 'Zero Account',
            'account_type' => '3p_seller',
            'marketplace' => 'US',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'status' => 'active',
        ]);

        $campaign = $this->createSimpleCampaign($zeroTenant, $account, 'ZERO-CMP-01');
        $adGroup = AdGroup::withoutGlobalScopes()->create([
            'tenant_id' => $zeroTenant->id,
            'ad_account_id' => $account->id,
            'campaign_id' => $campaign->id,
            'external_id' => 'ZERO-AG-01',
            'name' => 'Zero Group',
            'status' => 'enabled',
            'default_bid' => '0.5000',
            'sync_state' => 'synced',
        ]);

        // Day 1 (2026-12-21): ALL zeros (zero impressions, zero clicks, zero spend, zero sales, zero store_total_sales)
        // Day 2 (2026-12-22): Impressions=100, Clicks=0, Spend=25.00, Sales=0.00, StoreTotalSales=0.00 (previous = Day 1 = 0!)
        // Day 3 (2026-12-23): Impressions=500, Clicks=20, Spend=10.00, Sales=0.00, Orders=0, StoreTotalSales=0.00
        foreach ([
            ['2026-12-21', 0, 0, '0.00', '0.00', '0.00', 0, 0],
            ['2026-12-22', 100, 0, '25.00', '0.00', '0.00', 0, 0],
            ['2026-12-23', 500, 20, '10.00', '0.00', '0.00', 0, 0],
        ] as [$date, $imp, $clk, $spend, $adv, $other, $ord, $units]) {
            StoreDailySale::withoutGlobalScopes()->create([
                'tenant_id' => $zeroTenant->id,
                'store_id' => $store->id,
                'metric_date' => $date,
                'currency' => 'USD',
                'total_sales' => '0.00',
                'total_orders' => 0,
                'organic_sales' => '0.00',
            ]);

            foreach ([['account', $account->id], ['campaign', $campaign->id], ['ad_group', $adGroup->id]] as [$eType, $eId]) {
                AdDailyMetric::withoutGlobalScopes()->create([
                    'tenant_id' => $zeroTenant->id,
                    'platform_id' => $this->walmart->id,
                    'account_id' => $account->id,
                    'metric_date' => $date,
                    'entity_type' => $eType,
                    'entity_id' => $eId,
                    'currency' => 'USD',
                    'impressions' => $imp,
                    'clicks' => $clk,
                    'spend' => $spend,
                    'advertised_sales_14d' => $adv,
                    'other_sales_14d' => $other,
                    'sales_14d' => '0.00',
                    'orders_14d' => $ord,
                    'units_14d' => $units,
                ]);
            }

            AdPlacementDailyMetric::withoutGlobalScopes()->create([
                'tenant_id' => $zeroTenant->id,
                'account_id' => $account->id,
                'campaign_id' => $campaign->id,
                'metric_date' => $date,
                'placement_type' => 'search_ingrid',
                'device_type' => 'desktop',
                'currency' => 'USD',
                'impressions' => $imp,
                'clicks' => $clk,
                'spend' => $spend,
                'advertised_sales_14d' => $adv,
                'other_sales_14d' => $other,
                'sales_14d' => '0.00',
                'orders_14d' => $ord,
            ]);
        }

        $headers = $this->authHeaders($zeroAdmin);

        // Day 1 (all zeros & previous = 0): change_pct is '0.00', direction is 'flat'
        $day1Kpi = $this->getJson('/api/v1/dashboard/kpi?date_from=2026-12-21&date_to=2026-12-21', $headers);
        $day1Kpi->assertStatus(200)
            ->assertJsonPath('data.current.roas', '0.0000')
            ->assertJsonPath('data.current.acos', '0.00')
            ->assertJsonPath('data.current.tacos', '0.00')
            ->assertJsonPath('data.current.ctr', '0.00')
            ->assertJsonPath('data.current.cpc', '0.0000')
            ->assertJsonPath('data.current.cvr', '0.00')
            ->assertJsonPath('data.changes.spend.change_pct', '0.00')
            ->assertJsonPath('data.changes.spend.direction', 'flat')
            ->assertJsonPath('data.changes.roas.change_pct', '0.00');

        // Day 2 (previous = 0, current spend = 25.00, clicks = 0, sales = 0): change_pct is null when prev=0 & cur!=0
        $day2Kpi = $this->getJson('/api/v1/dashboard/kpi?date_from=2026-12-22&date_to=2026-12-22', $headers);
        $day2Kpi->assertStatus(200)
            ->assertJsonPath('data.current.spend', '25.00')
            ->assertJsonPath('data.current.roas', '0.0000')
            ->assertJsonPath('data.current.acos', '0.00')
            ->assertJsonPath('data.current.tacos', '0.00')
            ->assertJsonPath('data.current.ctr', '0.00')
            ->assertJsonPath('data.current.cpc', '0.0000')
            ->assertJsonPath('data.current.cvr', '0.00')
            ->assertJsonPath('data.changes.spend.change_pct', null)
            ->assertJsonPath('data.changes.spend.direction', 'up')
            ->assertJsonPath('data.changes.impressions.change_pct', null)
            ->assertJsonPath('data.changes.sales.change_pct', '0.00');

        // Day 3 (clicks > 0, sales = 0, orders = 0, store_total_sales = 0) across all remaining 5 endpoints
        $d3 = 'date_from=2026-12-23&date_to=2026-12-23';

        $this->getJson("/api/v1/dashboard/trends?{$d3}&granularity=day&compare=true", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.totals.ctr', '4.00')
            ->assertJsonPath('data.totals.cpc', '0.5000')
            ->assertJsonPath('data.totals.cvr', '0.00')
            ->assertJsonPath('data.totals.roas', '0.0000')
            ->assertJsonPath('data.totals.acos', '0.00')
            ->assertJsonPath('data.totals.tacos', '0.00');

        $this->getJson("/api/v1/analytics/drilldown?level=campaign&{$d3}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.summary.spend', '10.00')
            ->assertJsonPath('data.summary.tacos', '0.00')
            ->assertJsonPath('data.items.0.sales_share', '0.00')
            ->assertJsonPath('data.items.0.spend_share', '100.00');

        $this->getJson("/api/v1/analytics/placements?{$d3}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.summary.roas', '0.0000')
            ->assertJsonPath('data.summary.acos', '0.00')
            ->assertJsonPath('data.summary.tacos', '0.00');

        $this->getJson("/api/v1/analytics/quadrant?entity_type=campaign&mode=spend_acos&{$d3}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.y_benchmark', '0.00');

        $this->getJson("/api/v1/analytics/funnel?{$d3}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.conversions.ctr', '4.00')
            ->assertJsonPath('data.conversions.cvr', '0.00')
            ->assertJsonPath('data.conversions.impression_to_order_rate', '0.0000')
            ->assertJsonPath('data.conversions.units_per_order', '0.00')
            ->assertJsonPath('data.conversions.aov', '0.00')
            ->assertJsonPath('data.conversions.cost_per_order', '0.00')
            ->assertJsonPath('data.conversions.revenue_per_click', '0.0000');
    }

    private function createAcmeAnalystUser(string $email, string $name): User
    {
        /** @var User $user */
        $user = User::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $this->acme->id,
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'email_verified_at' => Carbon::now('UTC'),
            'is_platform_admin' => false,
            'status' => 'active',
        ]);

        app(TenantContext::class)->runInTenant((int) $this->acme->id, static function () use ($user): void {
            $user->syncRoles(['analyst']);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function createSimpleCampaign(Tenant $tenant, AdAccount $account, string $externalId): AdCampaign
    {
        /** @var AdCampaign $campaign */
        $campaign = AdCampaign::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'platform_id' => $this->walmart->id,
            'ad_account_id' => $account->id,
            'external_id' => $externalId,
            'name' => $externalId.' Name',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'auto',
            'status' => 'enabled',
            'daily_budget' => '100.00',
            'total_budget' => '1000.00',
            'start_date' => '2026-12-01',
            'sync_state' => 'synced',
        ]);

        return $campaign;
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
            $this->tokenCache[(int) $user->id] = $user->createToken('phase3-isolation-precision-test')->plainTextToken;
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
