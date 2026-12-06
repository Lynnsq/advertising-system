<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Ads\BulkAdMutationService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\ProcessBulkAdMutationJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AdSearchTermMetric;
use App\Models\AsyncTask;
use App\Models\CatalogProduct;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WalmartAdsOperationsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private User $acmeAdmin;

    private User $acmeOperator;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

    private AdAccount $acc1004;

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
        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();
        $this->acc1004 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1004')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach ([$this->acc1001->id, $this->acc1002->id, $this->acc1004->id] as $id) {
            $limiter->reset((int) $id);
        }
    }

    public function test_campaign_crud_dual_budget_min_bid_and_multiplier_preview_and_update(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        // Dual budget validation: SP daily < $10, total < $50, total < daily, SB daily < $50
        $this->postJson('/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Invalid SP Daily',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'manual',
            'daily_budget' => '9.50',
            'total_budget' => '100.00',
            'start_date' => '2026-12-06',
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postJson('/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Invalid SP Total Min',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'manual',
            'daily_budget' => '20.00',
            'total_budget' => '40.00',
            'start_date' => '2026-12-06',
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postJson('/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Invalid Total Below Daily',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'manual',
            'daily_budget' => '80.00',
            'total_budget' => '60.00',
            'start_date' => '2026-12-06',
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postJson('/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Invalid SB Daily',
            'campaign_type' => 'sponsored_brands',
            'targeting_type' => 'manual',
            'daily_budget' => '35.00',
            'total_budget' => '150.00',
            'start_date' => '2026-12-06',
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Create SP Manual campaign
        $createResp = $this->postJson('/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Walmart Ops SP Manual Campaign',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'manual',
            'status' => 'enabled',
            'daily_budget' => '55.00',
            'total_budget' => '550.00',
            'budget_rollover' => true,
            'start_date' => '2026-12-06',
            'placement_multipliers' => ['search_ingrid' => 50],
            'platform_multipliers' => ['mobile' => 40],
            'bidding_strategy' => 'dynamic_up_down',
        ], $opHeaders);

        $createResp->assertStatus(201)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.name', 'Walmart Ops SP Manual Campaign')
            ->assertJsonPath('data.daily_budget', '55.00')
            ->assertJsonPath('data.total_budget', '550.00')
            ->assertJsonPath('data.budget_rollover', true)
            ->assertJsonPath('data.sync_state', 'synced');
        $campaignId = (int) $createResp->json('data.id');

        // Update campaign
        $this->putJson("/api/v1/ads/campaigns/{$campaignId}", [
            'name' => 'Walmart Ops SP Manual Updated',
            'daily_budget' => '75.00',
            'total_budget' => '750.00',
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Walmart Ops SP Manual Updated')
            ->assertJsonPath('data.daily_budget', '75.00')
            ->assertJsonPath('data.sync_state', 'synced');

        // Multiplier preview: 1.50 * 1.50 * 1.40 = 3.1500 (+110.00%, < 2.5x)
        $previewOk = $this->postJson('/api/v1/ads/campaigns/multipliers/preview', [
            'base_bid' => '1.5000',
            'placement_multipliers' => ['search_ingrid' => 50],
            'platform_multipliers' => ['mobile' => 40],
        ], $opHeaders);
        $previewOk->assertStatus(200)
            ->assertJsonPath('data.max_effective_bid', '3.1500')
            ->assertJsonPath('data.increase_pct', '110.00')
            ->assertJsonPath('data.multiplier_factor', '2.1000')
            ->assertJsonPath('data.exceeds_warning', false);
        $this->assertCount(5, (array) $previewOk->json('data.matrix'));

        // Multiplier preview >= 2.5x redline (1.50 * 2.50 * 1.00 = 3.7500)
        $previewRedline = $this->postJson("/api/v1/ads/campaigns/{$campaignId}/multipliers/preview", [
            'base_bid' => '1.5000',
            'placement_multipliers' => ['search_ingrid' => 150],
            'platform_multipliers' => ['desktop' => 0],
        ], $opHeaders);
        $previewRedline->assertStatus(200)
            ->assertJsonPath('data.max_effective_bid', '3.7500')
            ->assertJsonPath('data.multiplier_factor', '2.5000')
            ->assertJsonPath('data.exceeds_warning', true);

        // Update multipliers on campaign
        $this->putJson("/api/v1/ads/campaigns/{$campaignId}/multipliers", [
            'base_bid' => '1.5000',
            'placement_multipliers' => ['search_ingrid' => 100, 'buy_box' => 30],
            'platform_multipliers' => ['mobile' => 50, 'desktop' => 10],
            'bidding_strategy' => 'dynamic_up_down',
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.placement_multipliers.search_ingrid', 100)
            ->assertJsonPath('data.platform_multipliers.mobile', 50)
            ->assertJsonPath('data.sync_state', 'synced');

        // Min bid checks on SP Auto vs SP Manual vs SB/SV
        $autoCmp = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $sbCmp = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();

        $this->postJson('/api/v1/ads/ad-groups', [
            'campaign_id' => $autoCmp->id,
            'name' => 'Below Min Auto Bid',
            'default_bid' => '0.1900',
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postJson('/api/v1/ads/ad-groups', [
            'campaign_id' => $campaignId,
            'name' => 'Below Min Manual Bid',
            'default_bid' => '0.2900',
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postJson('/api/v1/ads/ad-groups', [
            'campaign_id' => $sbCmp->id,
            'name' => 'Below Min SB Bid',
            'default_bid' => '0.4900',
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Delete campaign
        $this->deleteJson("/api/v1/ads/campaigns/{$campaignId}", [], $opHeaders)->assertStatus(200);
        $this->getJson("/api/v1/ads/campaigns/{$campaignId}", $opHeaders)
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
    }

    public function test_campaign_cross_account_clone_copies_full_structure_and_enforces_scope(): void
    {
        $sourceCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();

        // Operator cannot clone into unauthorized WM-ACC-1002 -> 40301
        $this->postJson("/api/v1/ads/campaigns/{$sourceCampaign->id}/clone", [
            'target_ad_account_id' => $this->acc1002->id,
            'name' => 'Unauthorized Target Clone',
        ], $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Admin clones CMP-ACME-1002 (2 ad groups, 3 items, 6 keywords, 2 negative keywords) into WM-ACC-1002
        $cloneResp = $this->postJson("/api/v1/ads/campaigns/{$sourceCampaign->id}/clone", [
            'target_ad_account_id' => $this->acc1002->id,
            'name' => 'Cloned Pillows & Blankets Structure',
            'include_ad_groups' => true,
            'include_items' => true,
            'include_keywords' => true,
            'include_negative_keywords' => true,
        ], $this->authHeaders($this->acmeAdmin));

        $cloneResp->assertStatus(201)
            ->assertJsonPath('data.ad_account_id', $this->acc1002->id)
            ->assertJsonPath('data.name', 'Cloned Pillows & Blankets Structure')
            ->assertJsonPath('data.ad_groups_count', 2)
            ->assertJsonPath('data.sync_state', 'synced');

        $clonedCampaignId = (int) $cloneResp->json('data.id');

        $clonedGroups = AdGroup::withoutGlobalScopes()->where('campaign_id', $clonedCampaignId)->get();
        $this->assertCount(2, $clonedGroups);
        $this->assertTrue($clonedGroups->every(fn (AdGroup $g): bool => (int) $g->ad_account_id === (int) $this->acc1002->id && $g->sync_state === 'synced'));

        $clonedItems = DB::table('ad_items')->where('campaign_id', $clonedCampaignId)->get();
        $this->assertCount(3, $clonedItems);

        $clonedKeywords = AdKeyword::withoutGlobalScopes()->where('campaign_id', $clonedCampaignId)->get();
        $this->assertCount(6, $clonedKeywords);

        $clonedNegatives = AdNegativeKeyword::withoutGlobalScopes()->where('campaign_id', $clonedCampaignId)->get();
        $this->assertCount(2, $clonedNegatives);
        $this->assertSame(1, $clonedNegatives->whereNull('ad_group_id')->count());
        $this->assertSame(1, $clonedNegatives->whereNotNull('ad_group_id')->count());
    }

    public function test_ad_group_crud_and_promoted_items_return_retail_readiness_warnings(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();

        $greenProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1001')->firstOrFail();
        $nonTop128Product = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1003')->firstOrFail();
        $outOfStockProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1006')->firstOrFail();

        // Check readiness endpoint across green / yellow (rank > 128) / red (out_of_stock)
        $readinessCheck = $this->postJson('/api/v1/catalog/products/check-readiness', [
            'product_ids' => [$greenProduct->id, $nonTop128Product->id, $outOfStockProduct->id],
        ], $opHeaders);
        $readinessCheck->assertStatus(200)
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.readiness.level', 'green')
            ->assertJsonPath('data.items.0.readiness.retail_ready', true)
            ->assertJsonPath('data.items.1.readiness.level', 'yellow')
            ->assertJsonPath('data.items.1.readiness.search_ingrid_eligible', false)
            ->assertJsonPath('data.items.2.readiness.level', 'red')
            ->assertJsonPath('data.items.2.readiness.retail_ready', false);

        // Create AdGroup
        $agResp = $this->postJson('/api/v1/ads/ad-groups', [
            'campaign_id' => $cmp1002->id,
            'name' => 'Readiness Verification AdGroup',
            'default_bid' => '0.8500',
        ], $opHeaders);
        $agResp->assertStatus(201)->assertJsonPath('data.sync_state', 'synced');
        $adGroupId = (int) $agResp->json('data.id');

        // Update & Show AdGroup
        $this->putJson("/api/v1/ads/ad-groups/{$adGroupId}", [
            'name' => 'Readiness Verification AdGroup v2',
            'default_bid' => '0.9500',
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.default_bid', '0.9500');

        $this->getJson("/api/v1/ads/ad-groups/{$adGroupId}", $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Readiness Verification AdGroup v2');

        // Promoted Item with Green SKU -> no warnings
        $greenItem = $this->postJson('/api/v1/ads/items', [
            'ad_group_id' => $adGroupId,
            'catalog_product_id' => $greenProduct->id,
            'bid' => '0.9000',
        ], $opHeaders);
        $greenItem->assertStatus(201)
            ->assertJsonPath('data.readiness.level', 'green')
            ->assertJsonPath('data.readiness_warnings', []);

        // Promoted Item with non-Top-128 SKU -> yellow + readiness_warnings
        $yellowItem = $this->postJson('/api/v1/ads/items', [
            'ad_group_id' => $adGroupId,
            'catalog_product_id' => $nonTop128Product->id,
            'bid' => '0.9000',
        ], $opHeaders);
        $yellowItem->assertStatus(201)
            ->assertJsonPath('data.readiness.level', 'yellow')
            ->assertJsonPath('data.readiness.search_ingrid_eligible', false);
        $this->assertNotEmpty($yellowItem->json('data.readiness_warnings'));

        // Promoted Item with out-of-stock SKU -> red + readiness_warnings
        $redItem = $this->postJson('/api/v1/ads/items', [
            'ad_group_id' => $adGroupId,
            'catalog_product_id' => $outOfStockProduct->id,
            'bid' => '0.9000',
        ], $opHeaders);
        $redItem->assertStatus(201)
            ->assertJsonPath('data.readiness.level', 'red')
            ->assertJsonPath('data.readiness.retail_ready', false);
        $this->assertNotEmpty($redItem->json('data.readiness_warnings'));

        // Delete AdGroup
        $this->deleteJson("/api/v1/ads/ad-groups/{$adGroupId}", [], $opHeaders)->assertStatus(200);
    }

    public function test_keywords_dual_entry_attribution_windows_and_currency_conversion(): void
    {
        $ag1002A = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();

        // Operator global keywords (10) vs drilldown by ad_group_id (3)
        $opGlobal = $this->getJson('/api/v1/ads/keywords?per_page=50', $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $this->assertSame(10, (int) $opGlobal->json('data.pagination.total'));

        $opDrill = $this->getJson("/api/v1/ads/keywords?ad_group_id={$ag1002A->id}", $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $this->assertSame(3, (int) $opDrill->json('data.pagination.total'));
        $drillIds = collect((array) $opDrill->json('data.items'))->pluck('id')->all();
        $globalIds = collect((array) $opGlobal->json('data.items'))->pluck('id')->all();
        foreach ($drillIds as $id) {
            $this->assertContains($id, $globalIds);
        }

        // Verify 3d / 14d / 30d attribution windows & Advertised + Other SKU Sales on KW-ACME-01
        $kw01 = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-01')->firstOrFail();

        $r3 = $this->getJson("/api/v1/ads/keywords/{$kw01->id}?attribution_window=3d", $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $r14 = $this->getJson("/api/v1/ads/keywords/{$kw01->id}?attribution_window=14d", $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $r30 = $this->getJson("/api/v1/ads/keywords/{$kw01->id}?attribution_window=30d", $this->authHeaders($this->acmeOperator))->assertStatus(200);

        foreach ([$r3, $r14, $r30] as $resp) {
            $m = (array) $resp->json('data.metrics');
            $this->assertSame(
                0,
                bccomp((string) $m['sales'], bcadd((string) $m['advertised_sales'], (string) $m['other_sales'], 2), 2),
            );
            $this->assertSame(1, bccomp((string) $m['advertised_sales'], '0.00', 2));
            $this->assertSame(1, bccomp((string) $m['other_sales'], '0.00', 2));
        }

        $this->assertGreaterThanOrEqual(0, bccomp((string) $r14->json('data.metrics.sales'), (string) $r3->json('data.metrics.sales'), 2));
        $this->assertGreaterThanOrEqual(0, bccomp((string) $r30->json('data.metrics.sales'), (string) $r14->json('data.metrics.sales'), 2));

        // Verify USD / CAD / MXN conversion on CAD keyword KW-ACME-21
        $kwCa = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-21')->firstOrFail();
        $metricsCalc = app(MetricsCalculator::class);

        $cadResp = $this->getJson("/api/v1/ads/keywords/{$kwCa->id}?display_currency=CAD&attribution_window=14d", $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $usdResp = $this->getJson("/api/v1/ads/keywords/{$kwCa->id}?display_currency=USD&attribution_window=14d", $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $mxnResp = $this->getJson("/api/v1/ads/keywords/{$kwCa->id}?display_currency=MXN&attribution_window=14d", $this->authHeaders($this->acmeAdmin))->assertStatus(200);

        $cadResp->assertJsonPath('data.metrics.currency', 'CAD');
        $usdResp->assertJsonPath('data.metrics.currency', 'USD');
        $mxnResp->assertJsonPath('data.metrics.currency', 'MXN');

        $spendCad = (string) $cadResp->json('data.metrics.spend');
        $spendUsd = (string) $usdResp->json('data.metrics.spend');
        $spendMxn = (string) $mxnResp->json('data.metrics.spend');

        // Acme CAD -> USD = 0.7250; USD -> MXN = 20.1500
        $expectedUsdSpend = $metricsCalc->roundHalfUp(bcmul($spendCad, '0.7250', 8), 2);
        $expectedUsdPivot = $metricsCalc->roundHalfUp(bcmul($spendCad, '0.7250', 10), 6);
        $expectedMxnSpend = $metricsCalc->roundHalfUp(bcmul($expectedUsdPivot, '20.1500', 10), 2);

        $this->assertSame($expectedUsdSpend, $spendUsd);
        $this->assertSame($expectedMxnSpend, $spendMxn);
    }

    public function test_search_term_closed_loop_list_harvest_and_negate(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        $autoGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1001A')->firstOrFail();
        $manualGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();

        // 1. Search term listing shows both terms in 'none' state
        $listResp = $this->getJson('/api/v1/ads/search-terms?harvested_status=none&per_page=50', $opHeaders)->assertStatus(200);
        $terms = collect((array) $listResp->json('data.items'))->pluck('search_term')->all();
        $this->assertContains('ergonomic pillow side sleeper', $terms);
        $this->assertContains('cheap hotel pillow bulk', $terms);

        // 2. Harvest into Manual AdGroup creates Keyword and updates harvested_status = 'harvested'
        $harvestResp = $this->postJson('/api/v1/ads/search-terms/harvest', [
            'target_ad_group_id' => $manualGroup->id,
            'match_type' => 'exact',
            'bid' => '1.1500',
            'items' => [
                ['search_term' => 'ergonomic pillow side sleeper', 'source_ad_group_id' => $autoGroup->id],
            ],
        ], $opHeaders);

        $harvestResp->assertStatus(200)
            ->assertJsonPath('data.processed', 1)
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.skipped_count', 0)
            ->assertJsonPath('data.created_keywords.0.keyword_text', 'ergonomic pillow side sleeper')
            ->assertJsonPath('data.created_keywords.0.match_type', 'exact')
            ->assertJsonPath('data.created_keywords.0.bid', '1.1500')
            ->assertJsonPath('data.created_keywords.0.sync_state', 'synced');

        $this->assertTrue(AdKeyword::withoutGlobalScopes()
            ->where('ad_group_id', $manualGroup->id)
            ->where('keyword_text', 'ergonomic pillow side sleeper')
            ->where('match_type', 'exact')
            ->exists());

        $this->assertSame(
            0,
            AdSearchTermMetric::withoutGlobalScopes()
                ->where('ad_group_id', $autoGroup->id)
                ->where('search_term', 'ergonomic pillow side sleeper')
                ->where('harvested_status', '!=', 'harvested')
                ->count(),
        );

        // Re-harvesting duplicates safely skips
        $this->postJson('/api/v1/ads/search-terms/harvest', [
            'target_ad_group_id' => $manualGroup->id,
            'match_type' => 'exact',
            'bid' => '1.1500',
            'items' => [
                ['search_term' => 'ergonomic pillow side sleeper', 'source_ad_group_id' => $autoGroup->id],
            ],
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.created_count', 0)
            ->assertJsonPath('data.skipped_count', 1);

        // 3. Negate wasteful search term creates NegativeKeyword and updates harvested_status = 'negated'
        $negateResp = $this->postJson('/api/v1/ads/search-terms/negate', [
            'level' => 'campaign',
            'campaign_id' => $autoGroup->campaign_id,
            'match_type' => 'negative_exact',
            'items' => [
                ['search_term' => 'cheap hotel pillow bulk', 'ad_group_id' => $autoGroup->id],
            ],
        ], $opHeaders);

        $negateResp->assertStatus(200)
            ->assertJsonPath('data.processed', 1)
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.created_negative_keywords.0.keyword_text', 'cheap hotel pillow bulk')
            ->assertJsonPath('data.created_negative_keywords.0.match_type', 'negative_exact')
            ->assertJsonPath('data.created_negative_keywords.0.sync_state', 'synced');

        $this->assertTrue(AdNegativeKeyword::withoutGlobalScopes()
            ->where('campaign_id', $autoGroup->campaign_id)
            ->where('keyword_text', 'cheap hotel pillow bulk')
            ->where('match_type', 'negative_exact')
            ->exists());

        $this->assertSame(
            0,
            AdSearchTermMetric::withoutGlobalScopes()
                ->where('ad_group_id', $autoGroup->id)
                ->where('search_term', 'cheap hotel pillow bulk')
                ->where('harvested_status', '!=', 'negated')
                ->count(),
        );

        // Search term API reflects updated statuses
        $this->getJson('/api/v1/ads/search-terms?harvested_status=harvested&keyword=ergonomic%20pillow%20side%20sleeper', $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.harvested_status', 'harvested');
        $this->getJson('/api/v1/ads/search-terms?harvested_status=negated&keyword=cheap%20hotel%20pillow%20bulk', $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.harvested_status', 'negated');
    }

    public function test_batch_operations_sync_under_100_and_async_over_100_on_bulk_ops_queue(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $ag1002A = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();
        $ag1002B = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002B')->firstOrFail();

        // 1. Campaigns synchronous batch (pct budget, fixed budget, pause, enable)
        $origBudget1 = (string) $cmp1001->daily_budget; // 120.00
        $origBudget2 = (string) $cmp1002->daily_budget; // 180.00

        $this->postJson('/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1001->id, $cmp1002->id],
            'action' => 'adjust_daily_budget_pct',
            'value_type' => 'percent',
            'value' => 25,
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.mode', 'sync')
            ->assertJsonPath('data.succeeded', 2);

        $this->assertSame(bcmul($origBudget1, '1.25', 2), (string) $cmp1001->fresh()?->daily_budget);
        $this->assertSame(bcmul($origBudget2, '1.25', 2), (string) $cmp1002->fresh()?->daily_budget);

        $this->postJson('/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1001->id],
            'action' => 'adjust_daily_budget_fixed',
            'value_type' => 'delta_fixed',
            'value' => '15.50',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.succeeded', 1);
        $this->assertSame('165.50', (string) $cmp1001->fresh()?->daily_budget);

        $this->postJson('/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1001->id],
            'action' => 'pause',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.succeeded', 1);
        $this->assertSame('paused', $cmp1001->fresh()?->status);

        $this->postJson('/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1001->id],
            'action' => 'enable',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.succeeded', 1);
        $this->assertSame('enabled', $cmp1001->fresh()?->status);

        // 2. AdGroups synchronous batch (pct + fixed default_bid + pause)
        $origAgBid = (string) $ag1002A->default_bid; // 1.1500
        $this->postJson('/api/v1/ads/ad-groups/batch', [
            'ids' => [$ag1002A->id, $ag1002B->id],
            'action' => 'adjust_default_bid_pct',
            'value_type' => 'percent',
            'value' => 10,
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.mode', 'sync')->assertJsonPath('data.succeeded', 2);

        $expectedAgBid = app(MetricsCalculator::class)->roundHalfUp(bcmul($origAgBid, '1.10', 8), 4);
        $this->assertSame($expectedAgBid, (string) $ag1002A->fresh()?->default_bid);

        // 3. Keywords synchronous batch (<= 100) including partial rule validation failure
        $kw1 = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-01')->firstOrFail();
        $kw2 = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-02')->firstOrFail();

        $this->postJson('/api/v1/ads/keywords/batch', [
            'ids' => [$kw1->id, $kw2->id],
            'action' => 'adjust_bid_fixed',
            'value_type' => 'delta_fixed',
            'value' => '0.2500',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.mode', 'sync')->assertJsonPath('data.succeeded', 2);
        $this->assertSame('1.6000', (string) $kw1->fresh()?->bid);

        // Validation error when resulting bid falls below SP Manual $0.30 minimum
        $this->postJson('/api/v1/ads/keywords/batch', [
            'ids' => [$kw1->id],
            'action' => 'set_bid',
            'value_type' => 'fixed',
            'value' => '0.1500',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.succeeded', 0)->assertJsonPath('data.failed', 1);

        // 4. Real >100 IDs (101 keywords) triggers async dispatch onto 'bulk_ops' queue and updates all 101 rows
        $createdKeywordIds = [];
        $now = '2026-12-06 00:00:00';
        $insertRows = [];
        for ($i = 1; $i <= 101; $i++) {
            $insertRows[] = [
                'tenant_id' => $this->acme->id,
                'ad_account_id' => $this->acc1001->id,
                'campaign_id' => $cmp1002->id,
                'ad_group_id' => $ag1002A->id,
                'external_id' => sprintf('KW-BULK-101-%03d', $i),
                'keyword_text' => sprintf('bulk test keyword %03d', $i),
                'match_type' => 'exact',
                'bid' => '1.0000',
                'status' => 'enabled',
                'sync_state' => 'synced',
                'sync_error' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('ad_keywords')->insert($insertRows);

        $createdKeywordIds = AdKeyword::withoutGlobalScopes()
            ->where('ad_account_id', $this->acc1001->id)
            ->where('external_id', 'like', 'KW-BULK-101-%')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        $this->assertCount(101, $createdKeywordIds);

        Queue::fake();

        $asyncResp = $this->postJson('/api/v1/ads/keywords/batch', [
            'ids' => $createdKeywordIds,
            'action' => 'adjust_bid_pct',
            'value_type' => 'percent',
            'value' => 20,
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);

        $asyncResp->assertStatus(202)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.mode', 'async')
            ->assertJsonPath('data.total', 101);

        $taskId = (int) $asyncResp->json('data.task_id');
        $this->assertGreaterThan(0, $taskId);

        Queue::assertPushedOn(
            'bulk_ops',
            ProcessBulkAdMutationJob::class,
            static fn (ProcessBulkAdMutationJob $job): bool => $job->taskId === $taskId,
        );

        // Execute the queued bulk job synchronously
        (new ProcessBulkAdMutationJob($taskId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(BulkAdMutationService::class),
        );

        $task = AsyncTask::withoutGlobalScopes()->findOrFail($taskId);
        $this->assertSame('completed', $task->status);
        $this->assertSame(100, (int) $task->progress);
        $this->assertSame(101, (int) $task->total_rows);
        $this->assertSame(101, (int) $task->processed_rows);
        $this->assertSame(101, (int) ($task->result_summary['succeeded'] ?? 0));
        $this->assertSame(0, (int) ($task->result_summary['failed'] ?? 0));

        // Verify all 101 keywords updated to 1.2000 and synced
        $updatedCount = AdKeyword::withoutGlobalScopes()
            ->whereIn('id', $createdKeywordIds)
            ->where('bid', '1.2000')
            ->where('sync_state', 'synced')
            ->count();
        $this->assertSame(101, $updatedCount);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('walmart-ops-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }
}
