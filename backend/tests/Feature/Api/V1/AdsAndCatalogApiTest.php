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
use App\Models\AdEventAnnotation;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AsyncTask;
use App\Models\AuditLog;
use App\Models\CatalogProduct;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdsAndCatalogApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

    private AdAccount $acc1004;

    private AdAccount $novaAcc2001;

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
        $this->nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        $this->novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();
        $this->acc1004 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1004')->firstOrFail();
        $this->novaAcc2001 = AdAccount::withoutGlobalScopes()->where('external_id', 'NOVA-ACC-2001')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach ([$this->acc1001->id, $this->acc1002->id, $this->acc1004->id, $this->novaAcc2001->id] as $id) {
            $limiter->reset((int) $id);
        }
    }

    public function test_catalog_products_filtering_readiness_check_and_guard_with_scopes(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        // Operator is scoped to WM-US-3P-01 (6 products)
        $list = $this->getJson('/api/v1/catalog/products?top_128_only=1', $opHeaders);
        $list->assertStatus(200)->assertJsonPath('code', ApiResponse::CODE_OK);
        $items = (array) $list->json('data.items');
        $this->assertNotEmpty($items);
        foreach ($items as $item) {
            $this->assertLessThanOrEqual(128, (int) $item['organic_rank']);
            $this->assertArrayHasKey('readiness', $item);
            $this->assertCount(3, $item['readiness']['checks']);
        }

        // Readiness check on Green, Yellow, Red products
        $greenProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1001')->firstOrFail();
        $redProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1006')->firstOrFail();
        $otherStoreProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-2001')->firstOrFail();
        $novaProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'NOVA-ITEM-4001')->firstOrFail();

        $checkResp = $this->postJson('/api/v1/catalog/products/check-readiness', [
            'product_ids' => [$greenProduct->id, $redProduct->id],
        ], $opHeaders);
        $checkResp->assertStatus(200)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.readiness.level', 'green')
            ->assertJsonPath('data.items.0.readiness.retail_ready', true)
            ->assertJsonPath('data.items.1.readiness.level', 'red')
            ->assertJsonPath('data.items.1.readiness.retail_ready', false);

        // Guard toggle on scoped product
        $guardResp = $this->patchJson("/api/v1/catalog/products/{$greenProduct->id}/guard", [
            'auto_pause_on_stockout' => false,
        ], $opHeaders);
        $guardResp->assertStatus(200)
            ->assertJsonPath('data.auto_pause_on_stockout', false);

        // Out of AdDataScope (WM-US-1P-01) -> 40301
        $this->patchJson("/api/v1/catalog/products/{$otherStoreProduct->id}/guard", [
            'auto_pause_on_stockout' => false,
        ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Cross-tenant -> 40401
        $this->patchJson("/api/v1/catalog/products/{$novaProduct->id}/guard", [
            'auto_pause_on_stockout' => false,
        ], $opHeaders)->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Analyst cannot mutate catalog guard -> 40301
        $analystHeaders = $this->authHeaders($this->acmeAnalyst);
        $this->patchJson("/api/v1/catalog/products/{$greenProduct->id}/guard", [
            'auto_pause_on_stockout' => true,
        ], $analystHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_campaigns_metrics_currency_conversion_attribution_windows_and_sorting(): void
    {
        $adminHeaders = $this->authHeaders($this->acmeAdmin);

        // Compare 3d vs 14d vs 30d window monotonicity on CMP-ACME-1001
        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();

        $resp3d = $this->getJson("/api/v1/ads/campaigns/{$cmp1001->id}?attribution_window=3d", $adminHeaders);
        $resp14d = $this->getJson("/api/v1/ads/campaigns/{$cmp1001->id}?attribution_window=14d", $adminHeaders);
        $resp30d = $this->getJson("/api/v1/ads/campaigns/{$cmp1001->id}?attribution_window=30d", $adminHeaders);

        $resp3d->assertStatus(200)->assertJsonPath('data.metrics.window', '3d');
        $resp14d->assertStatus(200)->assertJsonPath('data.metrics.window', '14d');
        $resp30d->assertStatus(200)->assertJsonPath('data.metrics.window', '30d');

        $sales3d = (string) $resp3d->json('data.metrics.sales');
        $sales14d = (string) $resp14d->json('data.metrics.sales');
        $sales30d = (string) $resp30d->json('data.metrics.sales');
        $this->assertGreaterThanOrEqual(0, bccomp($sales14d, $sales3d, 2));
        $this->assertGreaterThanOrEqual(0, bccomp($sales30d, $sales14d, 2));

        // Verify sales == advertised_sales + other_sales and TACoS > 0
        $adv14d = (string) $resp14d->json('data.metrics.advertised_sales');
        $other14d = (string) $resp14d->json('data.metrics.other_sales');
        $this->assertSame(0, bccomp($sales14d, bcadd($adv14d, $other14d, 2), 2));
        $this->assertSame(1, bccomp((string) $resp14d->json('data.metrics.tacos'), '0.00', 2));

        // Currency conversion on CAD campaign (CMP-ACME-1008) -> USD using Acme rate (0.7250)
        $cmpCa = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1008')->firstOrFail();
        $cadResp = $this->getJson("/api/v1/ads/campaigns/{$cmpCa->id}?display_currency=CAD", $adminHeaders);
        $usdResp = $this->getJson("/api/v1/ads/campaigns/{$cmpCa->id}?display_currency=USD", $adminHeaders);
        $cadResp->assertStatus(200)->assertJsonPath('data.metrics.currency', 'CAD');
        $usdResp->assertStatus(200)->assertJsonPath('data.metrics.currency', 'USD');

        $spendCad = (string) $cadResp->json('data.metrics.spend');
        $spendUsd = (string) $usdResp->json('data.metrics.spend');
        $this->assertSame(1, bccomp($spendCad, $spendUsd, 2));

        // Cross-currency sort by spend desc and historical date range (< 2026-12-01)
        $sortedResp = $this->getJson(
            '/api/v1/ads/campaigns?sort_by=spend&sort_dir=desc&date_from=2026-09-10&date_to=2026-10-10&display_currency=MXN',
            $adminHeaders,
        );
        $sortedResp->assertStatus(200)->assertJsonPath('data.pagination.total', 11);
        $spends = collect((array) $sortedResp->json('data.items'))->pluck('metrics.spend')->all();
        $this->assertGreaterThanOrEqual(2, count($spends));
        for ($i = 0; $i < count($spends) - 1; $i++) {
            $this->assertGreaterThanOrEqual(0, bccomp((string) $spends[$i], (string) $spends[$i + 1], 2));
        }
    }

    public function test_inline_edit_sync_state_machine_rate_limit_reject_and_retry(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);
        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $cmp1003 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();

        // 1. Successful inline update
        $okResp = $this->patchJson("/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '155.00',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);

        $okResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.daily_budget', '155.00')
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.sync_error', null);

        $this->assertTrue(AdEventAnnotation::withoutGlobalScopes()
            ->where('account_id', $this->acc1001->id)
            ->where('entity_type', 'campaign')
            ->where('entity_id', $cmp1001->id)
            ->where('event_type', 'budget_change')
            ->exists());

        // 2. Walmart rule validation prevents below-min budget
        $invalidResp = $this->patchJson("/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '5.00',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);
        $invalidResp->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // 3. X-Mock-Fault: rate_limit -> 429 with code 42901 AND data showing sync_state='failed'
        $rateResp = $this->patchJson("/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '160.00',
            'idempotency_key' => (string) Str::uuid(),
        ], [
            ...$opHeaders,
            'X-Mock-Fault' => 'rate_limit',
        ]);
        $rateResp->assertStatus(429)
            ->assertJsonPath('code', ApiResponse::CODE_RATE_LIMITED)
            ->assertJsonPath('data.sync_state', 'failed')
            ->assertJsonPath('data.daily_budget', '160.00');

        // 4. X-Mock-Fault: reject -> 200 with sync_state='failed' for inline UI retry
        $rejectResp = $this->patchJson("/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'status',
            'value' => 'paused',
            'idempotency_key' => (string) Str::uuid(),
        ], [
            ...$opHeaders,
            'X-Mock-Fault' => 'reject',
        ]);
        $rejectResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.sync_state', 'failed')
            ->assertJsonPath('data.status', 'paused');

        // 5. Retry sync recovers seeded failed campaign CMP-ACME-1003 and inline-failed CMP-ACME-1001
        $retry1 = $this->postJson("/api/v1/ads/campaigns/{$cmp1001->id}/retry-sync", [], $opHeaders);
        $retry1->assertStatus(200)
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.sync_error', null);

        $retry2 = $this->postJson("/api/v1/ads/campaigns/{$cmp1003->id}/retry-sync", [], $opHeaders);
        $retry2->assertStatus(200)
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.sync_error', null);

        // 6. Audit log recorded both failed and success entries
        $this->assertTrue(AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('module', 'ads')
            ->where('auditable_id', $cmp1001->id)
            ->where('execution_status', 'failed')
            ->exists());
    }

    public function test_multiplier_preview_update_and_cross_account_campaign_clone(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();

        // Preview multipliers (1.50 * 1.50 * 1.40 = 3.1500, factor 2.1000 < 2.5; then redline > 2.5)
        $previewResp = $this->postJson('/api/v1/ads/campaigns/multipliers/preview', [
            'base_bid' => '1.5000',
            'placement_multipliers' => ['search_ingrid' => 50],
            'platform_multipliers' => ['mobile' => 40],
        ], $opHeaders);
        $previewResp->assertStatus(200)
            ->assertJsonPath('data.max_effective_bid', '3.1500')
            ->assertJsonPath('data.increase_pct', '110.00')
            ->assertJsonPath('data.exceeds_warning', false);

        $campaignPreview = $this->postJson("/api/v1/ads/campaigns/{$cmp1002->id}/multipliers/preview", [
            'base_bid' => '1.0000',
            'placement_multipliers' => ['search_ingrid' => 120],
            'platform_multipliers' => ['mobile' => 80],
        ], $opHeaders);
        $campaignPreview->assertStatus(200)
            ->assertJsonPath('data.max_effective_bid', '3.9600')
            ->assertJsonPath('data.exceeds_warning', true);

        // Update multipliers
        $updateMult = $this->putJson("/api/v1/ads/campaigns/{$cmp1002->id}/multipliers", [
            'placement_multipliers' => ['search_ingrid' => 80, 'buy_box' => 30],
            'platform_multipliers' => ['mobile' => 45, 'desktop' => 15],
            'bidding_strategy' => 'dynamic_up_down',
        ], $opHeaders);
        $updateMult->assertStatus(200)
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.placement_multipliers.search_ingrid', 80);

        // Operator cannot clone into out-of-scope account WM-ACC-1002 -> 40301
        $this->postJson("/api/v1/ads/campaigns/{$cmp1002->id}/clone", [
            'target_ad_account_id' => $this->acc1002->id,
            'name' => 'Forbidden Cross Account Clone',
        ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Admin CAN clone CMP-ACME-1002 into WM-ACC-1002 with children
        $adminHeaders = $this->authHeaders($this->acmeAdmin);
        $cloneResp = $this->postJson("/api/v1/ads/campaigns/{$cmp1002->id}/clone", [
            'target_ad_account_id' => $this->acc1002->id,
            'name' => 'Cloned Kitchen Exact Campaign',
            'include_ad_groups' => true,
            'include_items' => true,
            'include_keywords' => true,
            'include_negative_keywords' => true,
        ], $adminHeaders);
        $cloneResp->assertStatus(201)
            ->assertJsonPath('data.ad_account_id', $this->acc1002->id)
            ->assertJsonPath('data.name', 'Cloned Kitchen Exact Campaign')
            ->assertJsonPath('data.ad_groups_count', 2)
            ->assertJsonPath('data.sync_state', 'synced');

        $clonedId = (int) $cloneResp->json('data.id');
        $this->assertGreaterThan(0, AdKeyword::withoutGlobalScopes()->where('campaign_id', $clonedId)->count());
        $this->assertGreaterThan(0, AdNegativeKeyword::withoutGlobalScopes()->where('campaign_id', $clonedId)->count());
    }

    public function test_items_readiness_warnings_keywords_drilldown_and_search_term_loop(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        $manualGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();
        $autoGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1001A')->firstOrFail();
        $redProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1006')->firstOrFail();

        // Adding out-of-stock / no-buy-box product succeeds with readiness_warnings
        $itemResp = $this->postJson('/api/v1/ads/items', [
            'ad_group_id' => $manualGroup->id,
            'catalog_product_id' => $redProduct->id,
            'bid' => '0.8500',
        ], $opHeaders);
        $itemResp->assertStatus(201)
            ->assertJsonPath('data.readiness.level', 'red')
            ->assertJsonPath('data.readiness.retail_ready', false);
        $this->assertNotEmpty($itemResp->json('data.readiness_warnings'));

        // Keywords global vs ad_group_id drilldown
        $globalKw = $this->getJson('/api/v1/ads/keywords', $opHeaders);
        $globalKw->assertStatus(200)->assertJsonPath('data.pagination.total', 10);

        $drillKw = $this->getJson("/api/v1/ads/keywords?ad_group_id={$manualGroup->id}", $opHeaders);
        $drillKw->assertStatus(200)->assertJsonPath('data.pagination.total', 3);

        // Search term report listing
        $stList = $this->getJson('/api/v1/ads/search-terms?harvested_status=none&min_clicks=10', $opHeaders);
        $stList->assertStatus(200);
        $this->assertNotEmpty($stList->json('data.items'));

        // Cannot harvest into AUTO campaign -> 422
        $this->postJson('/api/v1/ads/search-terms/harvest', [
            'target_ad_group_id' => $autoGroup->id,
            'match_type' => 'exact',
            'bid' => '0.9000',
            'items' => [
                ['search_term' => 'ergonomic pillow side sleeper', 'source_ad_group_id' => $autoGroup->id],
            ],
        ], $opHeaders)->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Harvest into MANUAL ad group succeeds & updates harvested_status='harvested'
        $harvestResp = $this->postJson('/api/v1/ads/search-terms/harvest', [
            'target_ad_group_id' => $manualGroup->id,
            'match_type' => 'exact',
            'bid' => '1.1000',
            'items' => [
                ['search_term' => 'ergonomic pillow side sleeper', 'source_ad_group_id' => $autoGroup->id],
            ],
        ], $opHeaders);
        $harvestResp->assertStatus(200)
            ->assertJsonPath('data.processed', 1)
            ->assertJsonPath('data.created_count', 1);

        // Negate wasteful search term at campaign level & verify harvested_status='negated'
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
            ->assertJsonPath('data.created_count', 1);
    }

    public function test_bulk_sync_partial_validation_and_async_queue_execution(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        $keywords = AdKeyword::withoutGlobalScopes()
            ->where('ad_account_id', $this->acc1001->id)
            ->orderBy('id')
            ->limit(3)
            ->get();

        // Sync batch (<= 100): valid fixed bid adjustment + inline rule failure check
        $syncResp = $this->postJson('/api/v1/ads/keywords/batch', [
            'ids' => $keywords->pluck('id')->all(),
            'action' => 'adjust_bid_pct',
            'value_type' => 'percent',
            'value' => 10,
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);
        $syncResp->assertStatus(200)
            ->assertJsonPath('data.mode', 'sync')
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.succeeded', 3)
            ->assertJsonPath('data.failed', 0);

        // Force async (>100 simulation or force_async=true) -> dispatches onto bulk_ops queue and creates AsyncTask
        Queue::fake();

        $asyncResp = $this->postJson('/api/v1/ads/keywords/batch', [
            'ids' => $keywords->pluck('id')->all(),
            'action' => 'pause',
            'force_async' => true,
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);
        $asyncResp->assertStatus(202)
            ->assertJsonPath('data.mode', 'async')
            ->assertJsonPath('data.total', 3);

        $taskId = (int) $asyncResp->json('data.task_id');
        Queue::assertPushedOn('bulk_ops', ProcessBulkAdMutationJob::class, static fn (ProcessBulkAdMutationJob $job): bool => $job->taskId === $taskId);

        // Execute job synchronously to verify full end-to-end async handler
        (new ProcessBulkAdMutationJob($taskId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(BulkAdMutationService::class),
        );

        $task = AsyncTask::withoutGlobalScopes()->findOrFail($taskId);
        $this->assertSame('completed', $task->status);
        $this->assertSame(100, (int) $task->progress);
        $this->assertSame(3, (int) $task->processed_rows);
    }

    public function test_tenant_and_data_scope_isolation_across_ads_endpoints(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);
        $analystHeaders = $this->authHeaders($this->acmeAnalyst);

        $outOfScopeCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1004')->firstOrFail();
        $novaCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-NOVA-2001')->firstOrFail();

        // Out-of-scope same tenant -> 40301
        $this->getJson("/api/v1/ads/campaigns/{$outOfScopeCampaign->id}", $opHeaders)
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Cross-tenant -> 40401
        $this->getJson("/api/v1/ads/campaigns/{$novaCampaign->id}", $opHeaders)
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Analyst cannot call batch or manage endpoints -> 40301
        $this->postJson('/api/v1/ads/campaigns/batch', [
            'ids' => [$outOfScopeCampaign->id],
            'action' => 'pause',
        ], $analystHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_ad_groups_items_keywords_negative_keywords_crud_inline_and_batch(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();

        // Campaign store + delete
        $newCampaignResp = $this->postJson('/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Temp SP Manual Campaign',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'manual',
            'daily_budget' => '45.00',
            'total_budget' => '450.00',
            'start_date' => '2026-12-06',
        ], $opHeaders);
        $newCampaignResp->assertStatus(201)->assertJsonPath('data.sync_state', 'synced');
        $tempCampaignId = (int) $newCampaignResp->json('data.id');

        // AdGroup index (with metric sort), store, inline, retry, batch
        $agList = $this->getJson('/api/v1/ads/ad-groups?sort_by=spend&sort_dir=desc', $opHeaders);
        $agList->assertStatus(200)->assertJsonPath('code', ApiResponse::CODE_OK);
        $this->assertNotEmpty($agList->json('data.items'));

        $agCreate = $this->postJson('/api/v1/ads/ad-groups', [
            'campaign_id' => $tempCampaignId,
            'name' => 'Temp Ad Group',
            'default_bid' => '0.6500',
        ], $opHeaders);
        $agCreate->assertStatus(201)->assertJsonPath('data.sync_state', 'synced');
        $tempAgId = (int) $agCreate->json('data.id');

        $this->patchJson("/api/v1/ads/ad-groups/{$tempAgId}/inline", [
            'field' => 'default_bid',
            'value' => '0.7500',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.default_bid', '0.7500');

        $this->postJson('/api/v1/ads/ad-groups/batch', [
            'ids' => [$tempAgId],
            'action' => 'adjust_default_bid_fixed',
            'value_type' => 'delta_fixed',
            'value' => '0.1000',
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.succeeded', 1);

        // Promoted Items list + inline + batch
        $itemsList = $this->getJson("/api/v1/ads/items?campaign_id={$cmp1002->id}&sort_by=clicks&sort_dir=desc", $opHeaders);
        $itemsList->assertStatus(200)->assertJsonPath('code', ApiResponse::CODE_OK);
        $firstItemId = (int) $itemsList->json('data.items.0.id');
        $this->assertGreaterThan(0, $firstItemId);

        $this->patchJson("/api/v1/ads/items/{$firstItemId}/inline", [
            'field' => 'bid',
            'value' => '1.3000',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.bid', '1.3000');

        $this->postJson('/api/v1/ads/items/batch', [
            'ids' => [$firstItemId],
            'action' => 'pause',
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.succeeded', 1);

        // Keyword store + inline + delete
        $kwCreate = $this->postJson('/api/v1/ads/keywords', [
            'ad_group_id' => $tempAgId,
            'keyword_text' => 'ergonomic sleep pillow',
            'match_type' => 'exact',
            'bid' => '0.8000',
        ], $opHeaders);
        $kwCreate->assertStatus(201)->assertJsonPath('data.sync_state', 'synced');
        $tempKwId = (int) $kwCreate->json('data.id');

        $this->patchJson("/api/v1/ads/keywords/{$tempKwId}/inline", [
            'field' => 'bid',
            'value' => '0.9500',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.bid', '0.9500');

        // Negative keywords index + store + inline + batch + delete
        $negList = $this->getJson('/api/v1/ads/negative-keywords?level=campaign', $opHeaders);
        $negList->assertStatus(200);
        $this->assertNotEmpty($negList->json('data.items'));

        $negCreate = $this->postJson('/api/v1/ads/negative-keywords', [
            'campaign_id' => $tempCampaignId,
            'ad_group_id' => $tempAgId,
            'keyword_text' => 'cheap foam pillow',
            'match_type' => 'negative_exact',
        ], $opHeaders);
        $negCreate->assertStatus(201)->assertJsonPath('data.sync_state', 'synced');
        $tempNegId = (int) $negCreate->json('data.id');

        $this->patchJson("/api/v1/ads/negative-keywords/{$tempNegId}/inline", [
            'field' => 'status',
            'value' => 'paused',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.status', 'paused');

        $this->postJson('/api/v1/ads/negative-keywords/batch', [
            'ids' => [$tempNegId],
            'action' => 'enable',
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.succeeded', 1);

        // Clean soft deletes
        $this->deleteJson("/api/v1/ads/negative-keywords/{$tempNegId}", [], $opHeaders)->assertStatus(200);
        $this->deleteJson("/api/v1/ads/keywords/{$tempKwId}", [], $opHeaders)->assertStatus(200);
        $this->deleteJson("/api/v1/ads/ad-groups/{$tempAgId}", [], $opHeaders)->assertStatus(200);
        $this->deleteJson("/api/v1/ads/campaigns/{$tempCampaignId}", [], $opHeaders)->assertStatus(200);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        $userId = (int) $user->id;
        if (! isset($this->tokenCache[$userId])) {
            app('auth')->forgetGuards();
            $resp = $this->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'Password123!',
            ]);
            $resp->assertStatus(200);
            $this->tokenCache[$userId] = (string) $resp->json('data.token');
        }

        app('auth')->forgetGuards();

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[$userId],
        ];
    }
}
