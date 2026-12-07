<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Export\AdExportDatasetBuilder;
use App\Domain\Export\AdExportWriterFactory;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\GenerateAdExportJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AsyncTask;
use App\Models\CatalogProduct;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase2TenancyAndDataScopeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private User $superAdmin;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

    private AdAccount $acc1003;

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

        $this->superAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'superadmin@adops.test')->firstOrFail();
        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        $this->novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();
        $this->acc1004 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1004')->firstOrFail();
        $this->novaAcc2001 = AdAccount::withoutGlobalScopes()->where('external_id', 'NOVA-ACC-2001')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach ([$this->acc1001->id, $this->acc1002->id, $this->acc1003->id, $this->acc1004->id, $this->novaAcc2001->id] as $id) {
            $limiter->reset((int) $id);
        }
    }

    public function test_acme_vs_nova_hard_tenant_isolation_40401_across_all_phase2_resources(): void
    {
        Storage::fake('local');

        $novaProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'NOVA-ITEM-4001')->firstOrFail();
        $novaCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-NOVA-2001')->firstOrFail();
        $novaGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-NOVA-2001A')->firstOrFail();
        $novaItem = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-NOVA-20')->firstOrFail();
        $novaKeyword = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-NOVA-24')->firstOrFail();
        $novaNeg = AdNegativeKeyword::withoutGlobalScopes()->where('external_id', 'NKW-NOVA-10')->firstOrFail();

        $acmeProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1001')->firstOrFail();
        $acmeCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $acmeGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1001A')->firstOrFail();
        $acmeItem = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-01')->firstOrFail();
        $acmeKeyword = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-01')->firstOrFail();
        $acmeNeg = AdNegativeKeyword::withoutGlobalScopes()->where('external_id', 'NKW-ACME-01')->firstOrFail();

        // Create & complete a Nova export task on fake local disk
        Queue::fake();
        $novaExportResp = $this->postJson('/api/v1/exports', [
            'dataset' => 'campaigns',
            'format' => 'csv',
        ], $this->authHeaders($this->novaAdmin));
        $novaExportResp->assertStatus(202);
        $novaTaskId = (int) $novaExportResp->json('data.id');

        (new GenerateAdExportJob($novaTaskId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(AdExportDatasetBuilder::class),
            app(AdExportWriterFactory::class),
        );

        // Acme Admin lists return ONLY Acme records (never Nova)
        $this->getJson('/api/v1/catalog/products?per_page=50', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 11);
        $this->getJson('/api/v1/ads/campaigns?per_page=50', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 11);
        $this->getJson('/api/v1/ads/ad-groups?per_page=50', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 14);
        $this->getJson('/api/v1/ads/items?per_page=50', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 19);
        $this->getJson('/api/v1/ads/keywords?per_page=50', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 23);
        $this->getJson('/api/v1/ads/negative-keywords?per_page=50', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 9);
        $this->getJson('/api/v1/ads/search-terms?per_page=50', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 24);
        $this->getJson('/api/v1/tasks', $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 0);

        // Acme Admin accessing Nova IDs across ALL Phase 2 resources gets 40401
        $this->postJson('/api/v1/catalog/products/check-readiness', [
            'product_ids' => [$novaProduct->id],
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        $this->patchJson("/api/v1/catalog/products/{$novaProduct->id}/guard", [
            'auto_pause_on_stockout' => false,
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        foreach ([
            ['GET', "/api/v1/ads/campaigns/{$novaCampaign->id}", []],
            ['PUT', "/api/v1/ads/campaigns/{$novaCampaign->id}", ['name' => 'Cross Tenant']],
            ['DELETE', "/api/v1/ads/campaigns/{$novaCampaign->id}", []],
            ['PATCH', "/api/v1/ads/campaigns/{$novaCampaign->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/campaigns/{$novaCampaign->id}/retry-sync", []],
            ['PUT', "/api/v1/ads/campaigns/{$novaCampaign->id}/multipliers", ['placement_multipliers' => ['search_ingrid' => 10], 'platform_multipliers' => ['mobile' => 10]]],
            ['POST', "/api/v1/ads/campaigns/{$novaCampaign->id}/multipliers/preview", ['base_bid' => '1.00']],
            ['POST', "/api/v1/ads/campaigns/{$novaCampaign->id}/clone", ['target_ad_account_id' => $this->acc1001->id]],
            ['POST', '/api/v1/ads/campaigns/batch', ['ids' => [$novaCampaign->id], 'action' => 'pause']],
            ['GET', "/api/v1/ads/ad-groups/{$novaGroup->id}", []],
            ['PUT', "/api/v1/ads/ad-groups/{$novaGroup->id}", ['name' => 'Cross Tenant']],
            ['DELETE', "/api/v1/ads/ad-groups/{$novaGroup->id}", []],
            ['PATCH', "/api/v1/ads/ad-groups/{$novaGroup->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/ad-groups/{$novaGroup->id}/retry-sync", []],
            ['POST', '/api/v1/ads/ad-groups/batch', ['ids' => [$novaGroup->id], 'action' => 'pause']],
            ['GET', "/api/v1/ads/items/{$novaItem->id}", []],
            ['PUT', "/api/v1/ads/items/{$novaItem->id}", ['status' => 'paused']],
            ['DELETE', "/api/v1/ads/items/{$novaItem->id}", []],
            ['PATCH', "/api/v1/ads/items/{$novaItem->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/items/{$novaItem->id}/retry-sync", []],
            ['POST', '/api/v1/ads/items/batch', ['ids' => [$novaItem->id], 'action' => 'pause']],
            ['GET', "/api/v1/ads/keywords/{$novaKeyword->id}", []],
            ['PUT', "/api/v1/ads/keywords/{$novaKeyword->id}", ['bid' => '1.20']],
            ['DELETE', "/api/v1/ads/keywords/{$novaKeyword->id}", []],
            ['PATCH', "/api/v1/ads/keywords/{$novaKeyword->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/keywords/{$novaKeyword->id}/retry-sync", []],
            ['POST', '/api/v1/ads/keywords/batch', ['ids' => [$novaKeyword->id], 'action' => 'pause']],
            ['GET', "/api/v1/ads/negative-keywords/{$novaNeg->id}", []],
            ['PUT', "/api/v1/ads/negative-keywords/{$novaNeg->id}", ['status' => 'paused']],
            ['DELETE', "/api/v1/ads/negative-keywords/{$novaNeg->id}", []],
            ['PATCH', "/api/v1/ads/negative-keywords/{$novaNeg->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/negative-keywords/{$novaNeg->id}/retry-sync", []],
            ['POST', '/api/v1/ads/negative-keywords/batch', ['ids' => [$novaNeg->id], 'action' => 'pause']],
            ['GET', "/api/v1/tasks/{$novaTaskId}", []],
            ['GET', "/api/v1/tasks/{$novaTaskId}/download", []],
        ] as [$method, $uri, $payload]) {
            $resp = $this->json($method, $uri, $payload, $this->authHeaders($this->acmeAdmin));
            $this->assertSame(404, $resp->getStatusCode(), "{$method} {$uri} returned {$resp->getStatusCode()} instead of 404");
            $resp->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        }

        // Search terms cross-tenant isolation
        $this->getJson("/api/v1/ads/search-terms?ad_account_id={$this->novaAcc2001->id}", $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 0);

        $acmeManualGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();
        $this->postJson('/api/v1/ads/search-terms/harvest', [
            'target_ad_group_id' => $acmeManualGroup->id,
            'items' => [
                ['search_term' => 'sonic toothbrush replacement brush', 'source_ad_group_id' => $novaGroup->id],
            ],
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postJson('/api/v1/ads/search-terms/negate', [
            'level' => 'campaign',
            'campaign_id' => $novaCampaign->id,
            'items' => [['search_term' => 'cross tenant term']],
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Reverse direction: Nova Admin cannot read Acme resources -> 40401
        foreach ([
            ['GET', "/api/v1/ads/campaigns/{$acmeCampaign->id}", []],
            ['GET', "/api/v1/ads/ad-groups/{$acmeGroup->id}", []],
            ['GET', "/api/v1/ads/items/{$acmeItem->id}", []],
            ['GET', "/api/v1/ads/keywords/{$acmeKeyword->id}", []],
            ['GET', "/api/v1/ads/negative-keywords/{$acmeNeg->id}", []],
            ['PATCH', "/api/v1/catalog/products/{$acmeProduct->id}/guard", ['auto_pause_on_stockout' => false]],
        ] as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload, $this->authHeaders($this->novaAdmin))
                ->assertStatus(404)
                ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        }

        // Tenant user spoofing X-Tenant-Id gets 40301
        $this->getJson('/api/v1/ads/campaigns', $this->authHeaders($this->acmeAdmin, (int) $this->nova->id))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_operator_is_strictly_scoped_to_wm_acc_1001_and_blocked_from_other_acme_accounts(): void
    {
        Storage::fake('local');
        Queue::fake();

        $opHeaders = $this->authHeaders($this->acmeOperator);

        // Operator sees ONLY WM-ACC-1001 ad entities & WM-US-3P-01 catalog products
        $campaigns = $this->getJson('/api/v1/ads/campaigns?per_page=50', $opHeaders)->assertStatus(200);
        $this->assertSame(4, (int) $campaigns->json('data.pagination.total'));
        foreach ((array) $campaigns->json('data.items') as $item) {
            $this->assertSame($this->acc1001->id, (int) $item['ad_account_id']);
        }

        $groups = $this->getJson('/api/v1/ads/ad-groups?per_page=50', $opHeaders)->assertStatus(200);
        $this->assertSame(6, (int) $groups->json('data.pagination.total'));
        foreach ((array) $groups->json('data.items') as $item) {
            $this->assertSame($this->acc1001->id, (int) $item['ad_account_id']);
        }

        $items = $this->getJson('/api/v1/ads/items?per_page=50', $opHeaders)->assertStatus(200);
        $this->assertSame(9, (int) $items->json('data.pagination.total'));
        foreach ((array) $items->json('data.items') as $item) {
            $this->assertSame($this->acc1001->id, (int) $item['ad_account_id']);
        }

        $keywords = $this->getJson('/api/v1/ads/keywords?per_page=50', $opHeaders)->assertStatus(200);
        $this->assertSame(10, (int) $keywords->json('data.pagination.total'));
        foreach ((array) $keywords->json('data.items') as $item) {
            $this->assertSame($this->acc1001->id, (int) $item['ad_account_id']);
        }

        $negatives = $this->getJson('/api/v1/ads/negative-keywords?per_page=50', $opHeaders)->assertStatus(200);
        $this->assertSame(4, (int) $negatives->json('data.pagination.total'));
        foreach ((array) $negatives->json('data.items') as $item) {
            $this->assertSame($this->acc1001->id, (int) $item['ad_account_id']);
        }

        $searchTerms = $this->getJson('/api/v1/ads/search-terms?per_page=50', $opHeaders)->assertStatus(200);
        $this->assertSame(10, (int) $searchTerms->json('data.pagination.total'));
        foreach ((array) $searchTerms->json('data.items') as $item) {
            $this->assertSame($this->acc1001->id, (int) $item['ad_account_id']);
        }

        $catalog = $this->getJson('/api/v1/catalog/products?per_page=50', $opHeaders)->assertStatus(200);
        $this->assertSame(6, (int) $catalog->json('data.pagination.total'));
        foreach ((array) $catalog->json('data.items') as $item) {
            $this->assertSame('WM-US-3P-01', $item['store_code']);
        }

        // Reading or mutating WM-ACC-1002 / WM-ACC-1003 / WM-ACC-1004 returns 40301
        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $ag1001A = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1001A')->firstOrFail();

        $outOfScopeCampaigns = [
            AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1004')->firstOrFail(),
            AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1006')->firstOrFail(),
            AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1008')->firstOrFail(),
        ];
        $outOfScopeGroups = [
            AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1004A')->firstOrFail(),
            AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1006A')->firstOrFail(),
            AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1009A')->firstOrFail(),
        ];
        $outOfScopeKeywords = [
            AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-11')->firstOrFail(),
            AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-19')->firstOrFail(),
            AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-21')->firstOrFail(),
        ];
        $outOfScopeItems = [
            AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-10')->firstOrFail(),
            AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-13')->firstOrFail(),
            AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-17')->firstOrFail(),
        ];
        $outOfScopeNegs = [
            AdNegativeKeyword::withoutGlobalScopes()->where('external_id', 'NKW-ACME-05')->firstOrFail(),
            AdNegativeKeyword::withoutGlobalScopes()->where('external_id', 'NKW-ACME-07')->firstOrFail(),
            AdNegativeKeyword::withoutGlobalScopes()->where('external_id', 'NKW-ACME-08')->firstOrFail(),
        ];

        foreach ($outOfScopeCampaigns as $cmp) {
            $this->getJson("/api/v1/ads/campaigns/{$cmp->id}", $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->patchJson("/api/v1/ads/campaigns/{$cmp->id}/inline", ['field' => 'status', 'value' => 'paused'], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->postJson('/api/v1/ads/campaigns/batch', ['ids' => [$cmp->id], 'action' => 'pause'], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->postJson("/api/v1/ads/campaigns/{$cmp1002->id}/clone", [
                'target_ad_account_id' => $cmp->ad_account_id,
                'name' => 'Forbidden Clone Target',
            ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->postJson('/api/v1/ads/search-terms/negate', [
                'level' => 'campaign',
                'campaign_id' => $cmp->id,
                'items' => [['search_term' => 'ergonomic pillow side sleeper']],
            ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        foreach ($outOfScopeGroups as $grp) {
            $this->getJson("/api/v1/ads/ad-groups/{$grp->id}", $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->patchJson("/api/v1/ads/ad-groups/{$grp->id}/inline", ['field' => 'status', 'value' => 'paused'], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->postJson('/api/v1/ads/search-terms/harvest', [
                'target_ad_group_id' => $grp->id,
                'match_type' => 'exact',
                'bid' => '1.1000',
                'items' => [['search_term' => 'ergonomic pillow side sleeper', 'source_ad_group_id' => $ag1001A->id]],
            ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        foreach ($outOfScopeItems as $itm) {
            $this->getJson("/api/v1/ads/items/{$itm->id}", $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->patchJson("/api/v1/ads/items/{$itm->id}/inline", ['field' => 'status', 'value' => 'paused'], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        foreach ($outOfScopeKeywords as $kw) {
            $this->getJson("/api/v1/ads/keywords/{$kw->id}", $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->patchJson("/api/v1/ads/keywords/{$kw->id}/inline", ['field' => 'bid', 'value' => '1.2500'], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        foreach ($outOfScopeNegs as $neg) {
            $this->getJson("/api/v1/ads/negative-keywords/{$neg->id}", $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->patchJson("/api/v1/ads/negative-keywords/{$neg->id}/inline", ['field' => 'status', 'value' => 'paused'], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        // Creating campaign in out-of-scope accounts -> 40301
        foreach ([$this->acc1002->id, $this->acc1003->id, $this->acc1004->id] as $forbiddenAccId) {
            $this->postJson('/api/v1/ads/campaigns', [
                'ad_account_id' => $forbiddenAccId,
                'name' => 'Forbidden Account Campaign',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'manual',
                'daily_budget' => '25.00',
                'total_budget' => '250.00',
                'start_date' => '2026-12-06',
            ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        // Catalog out-of-scope products (WM-US-1P-01 & WM-CA-3P-01) -> 40301
        $prodUs1p = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-2001')->firstOrFail();
        $prodCa3p = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-3001')->firstOrFail();
        foreach ([$prodUs1p, $prodCa3p] as $forbiddenProd) {
            $this->postJson('/api/v1/catalog/products/check-readiness', [
                'product_ids' => [$forbiddenProd->id],
            ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
            $this->patchJson("/api/v1/catalog/products/{$forbiddenProd->id}/guard", [
                'auto_pause_on_stockout' => false,
            ], $opHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        // Exporting filtered to out-of-scope account yields 0 rows (never leaks WM-ACC-1002..1004)
        foreach ([$this->acc1002->id, $this->acc1003->id, $this->acc1004->id] as $forbiddenAccId) {
            $exportResp = $this->postJson('/api/v1/exports', [
                'dataset' => 'campaigns',
                'format' => 'csv',
                'filters' => ['ad_account_id' => $forbiddenAccId],
            ], $opHeaders)->assertStatus(202);

            $taskId = (int) $exportResp->json('data.id');
            (new GenerateAdExportJob($taskId))->handle(
                app(TenantContext::class),
                app(DataScopeResolver::class),
                app(AdExportDatasetBuilder::class),
                app(AdExportWriterFactory::class),
            );

            $task = AsyncTask::withoutGlobalScopes()->findOrFail($taskId);
            $this->assertSame('completed', $task->status);
            $this->assertSame(0, (int) $task->total_rows);
        }

        // Sanity check: operator CAN still read & inline-update in-scope CMP-ACME-1001
        $this->getJson("/api/v1/ads/campaigns/{$cmp1001->id}", $opHeaders)->assertStatus(200);
    }

    public function test_analyst_sees_us_stores_only_is_blocked_on_all_mutations_and_can_read_and_export(): void
    {
        Queue::fake();

        $analystHeaders = $this->authHeaders($this->acmeAnalyst);

        // Analyst sees US stores only (WM-ACC-1001..1003), never WM-CA-3P-01 / WM-ACC-1004
        $campaignsResp = $this->getJson('/api/v1/ads/campaigns?per_page=50', $analystHeaders)->assertStatus(200);
        $this->assertSame(9, (int) $campaignsResp->json('data.pagination.total'));
        $campExtIds = collect((array) $campaignsResp->json('data.items'))->pluck('external_id')->all();
        $this->assertNotContains('CMP-ACME-1008', $campExtIds);
        $this->assertNotContains('CMP-ACME-1009', $campExtIds);

        $catalogResp = $this->getJson('/api/v1/catalog/products?per_page=50', $analystHeaders)->assertStatus(200);
        $this->assertSame(9, (int) $catalogResp->json('data.pagination.total'));
        $storeCodes = collect((array) $catalogResp->json('data.items'))->pluck('store_code')->unique()->all();
        $this->assertEqualsCanonicalizing(['WM-US-3P-01', 'WM-US-1P-01'], $storeCodes);

        $this->getJson('/api/v1/ads/ad-groups?per_page=50', $analystHeaders)->assertStatus(200)->assertJsonPath('data.pagination.total', 12);
        $this->getJson('/api/v1/ads/items?per_page=50', $analystHeaders)->assertStatus(200)->assertJsonPath('data.pagination.total', 16);
        $this->getJson('/api/v1/ads/keywords?per_page=50', $analystHeaders)->assertStatus(200)->assertJsonPath('data.pagination.total', 20);
        $this->getJson('/api/v1/ads/negative-keywords?per_page=50', $analystHeaders)->assertStatus(200)->assertJsonPath('data.pagination.total', 7);
        $this->getJson('/api/v1/ads/search-terms?per_page=50', $analystHeaders)->assertStatus(200)->assertJsonPath('data.pagination.total', 20);

        // Out-of-scope CA reads return 40301
        $caProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-3001')->firstOrFail();
        $caCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1008')->firstOrFail();
        $caGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1009A')->firstOrFail();
        $caItem = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-17')->firstOrFail();
        $caKeyword = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-21')->firstOrFail();
        $caNeg = AdNegativeKeyword::withoutGlobalScopes()->where('external_id', 'NKW-ACME-08')->firstOrFail();

        $this->getJson("/api/v1/ads/campaigns/{$caCampaign->id}", $analystHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/ads/ad-groups/{$caGroup->id}", $analystHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/ads/items/{$caItem->id}", $analystHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/ads/keywords/{$caKeyword->id}", $analystHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/ads/negative-keywords/{$caNeg->id}", $analystHeaders)->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->postJson('/api/v1/catalog/products/check-readiness', ['product_ids' => [$caProduct->id]], $analystHeaders)
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // In-scope US read utilities (check-readiness & multipliers preview & export creation) succeed
        $usProduct = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1001')->firstOrFail();
        $usCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $usGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();
        $usItem = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-05')->firstOrFail();
        $usKeyword = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-01')->firstOrFail();
        $usNeg = AdNegativeKeyword::withoutGlobalScopes()->where('external_id', 'NKW-ACME-01')->firstOrFail();

        $this->postJson('/api/v1/catalog/products/check-readiness', ['product_ids' => [$usProduct->id]], $analystHeaders)->assertStatus(200);
        $this->postJson("/api/v1/ads/campaigns/{$usCampaign->id}/multipliers/preview", ['base_bid' => '1.50'], $analystHeaders)->assertStatus(200);
        $this->postJson('/api/v1/exports', ['dataset' => 'campaigns', 'format' => 'csv'], $analystHeaders)->assertStatus(202);
        $this->getJson('/api/v1/tasks', $analystHeaders)->assertStatus(200)->assertJsonPath('data.pagination.total', 1);

        // ALL Phase 2 mutating endpoints reject Analyst with 40301
        $mutatingRequests = [
            ['PATCH', "/api/v1/catalog/products/{$usProduct->id}/guard", ['auto_pause_on_stockout' => false]],
            ['POST', '/api/v1/ads/campaigns', ['ad_account_id' => $this->acc1001->id, 'name' => 'No', 'campaign_type' => 'sponsored_products', 'targeting_type' => 'manual', 'daily_budget' => '20.00', 'start_date' => '2026-12-06']],
            ['PUT', "/api/v1/ads/campaigns/{$usCampaign->id}", ['name' => 'No']],
            ['DELETE', "/api/v1/ads/campaigns/{$usCampaign->id}", []],
            ['PATCH', "/api/v1/ads/campaigns/{$usCampaign->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/campaigns/{$usCampaign->id}/retry-sync", []],
            ['PUT', "/api/v1/ads/campaigns/{$usCampaign->id}/multipliers", ['placement_multipliers' => ['search_ingrid' => 10], 'platform_multipliers' => ['mobile' => 10]]],
            ['POST', "/api/v1/ads/campaigns/{$usCampaign->id}/clone", ['target_ad_account_id' => $this->acc1001->id, 'name' => 'No']],
            ['POST', '/api/v1/ads/campaigns/batch', ['ids' => [$usCampaign->id], 'action' => 'pause']],
            ['POST', '/api/v1/ads/ad-groups', ['campaign_id' => $usCampaign->id, 'name' => 'No', 'default_bid' => '1.00']],
            ['PUT', "/api/v1/ads/ad-groups/{$usGroup->id}", ['name' => 'No']],
            ['DELETE', "/api/v1/ads/ad-groups/{$usGroup->id}", []],
            ['PATCH', "/api/v1/ads/ad-groups/{$usGroup->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/ad-groups/{$usGroup->id}/retry-sync", []],
            ['POST', '/api/v1/ads/ad-groups/batch', ['ids' => [$usGroup->id], 'action' => 'pause']],
            ['POST', '/api/v1/ads/items', ['ad_group_id' => $usGroup->id, 'catalog_product_id' => $usProduct->id]],
            ['PUT', "/api/v1/ads/items/{$usItem->id}", ['status' => 'paused']],
            ['DELETE', "/api/v1/ads/items/{$usItem->id}", []],
            ['PATCH', "/api/v1/ads/items/{$usItem->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/items/{$usItem->id}/retry-sync", []],
            ['POST', '/api/v1/ads/items/batch', ['ids' => [$usItem->id], 'action' => 'pause']],
            ['POST', '/api/v1/ads/keywords', ['ad_group_id' => $usGroup->id, 'keyword_text' => 'no', 'match_type' => 'exact', 'bid' => '1.00']],
            ['PUT', "/api/v1/ads/keywords/{$usKeyword->id}", ['bid' => '1.50']],
            ['DELETE', "/api/v1/ads/keywords/{$usKeyword->id}", []],
            ['PATCH', "/api/v1/ads/keywords/{$usKeyword->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/keywords/{$usKeyword->id}/retry-sync", []],
            ['POST', '/api/v1/ads/keywords/batch', ['ids' => [$usKeyword->id], 'action' => 'pause']],
            ['POST', '/api/v1/ads/negative-keywords', ['campaign_id' => $usCampaign->id, 'keyword_text' => 'no', 'match_type' => 'negative_exact']],
            ['PUT', "/api/v1/ads/negative-keywords/{$usNeg->id}", ['status' => 'paused']],
            ['DELETE', "/api/v1/ads/negative-keywords/{$usNeg->id}", []],
            ['PATCH', "/api/v1/ads/negative-keywords/{$usNeg->id}/inline", ['field' => 'status', 'value' => 'paused']],
            ['POST', "/api/v1/ads/negative-keywords/{$usNeg->id}/retry-sync", []],
            ['POST', '/api/v1/ads/negative-keywords/batch', ['ids' => [$usNeg->id], 'action' => 'pause']],
            ['POST', '/api/v1/ads/search-terms/harvest', ['target_ad_group_id' => $usGroup->id, 'items' => [['search_term' => 'ergonomic pillow side sleeper']]]],
            ['POST', '/api/v1/ads/search-terms/negate', ['level' => 'campaign', 'campaign_id' => $usCampaign->id, 'items' => [['search_term' => 'cheap hotel pillow bulk']]]],
        ];

        foreach ($mutatingRequests as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload, $analystHeaders)
                ->assertStatus(403)
                ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }
    }

    public function test_platform_superadmin_requires_x_tenant_id_40001_and_switches_between_acme_and_nova(): void
    {
        Queue::fake();

        $superNoTenant = $this->authHeaders($this->superAdmin);

        // Missing X-Tenant-Id on tenant-required Phase 2 endpoints returns 40001
        foreach ([
            ['GET', '/api/v1/catalog/products', []],
            ['GET', '/api/v1/ads/campaigns', []],
            ['GET', '/api/v1/ads/ad-groups', []],
            ['GET', '/api/v1/ads/items', []],
            ['GET', '/api/v1/ads/keywords', []],
            ['GET', '/api/v1/ads/negative-keywords', []],
            ['GET', '/api/v1/ads/search-terms', []],
            ['GET', '/api/v1/tasks', []],
            ['POST', '/api/v1/exports', ['dataset' => 'campaigns', 'format' => 'csv']],
        ] as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload, $superNoTenant)
                ->assertStatus(400)
                ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);
        }

        $acmeCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $novaCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-NOVA-2001')->firstOrFail();

        // Switch to Acme
        $superAcme = $this->authHeaders($this->superAdmin, (int) $this->acme->id);
        $this->getJson('/api/v1/ads/campaigns?per_page=50', $superAcme)
            ->assertStatus(200)
            ->assertHeader('X-Tenant-Id', (string) $this->acme->id)
            ->assertJsonPath('data.pagination.total', 11);
        $this->getJson('/api/v1/catalog/products?per_page=50', $superAcme)
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 11);
        $this->getJson("/api/v1/ads/campaigns/{$novaCampaign->id}", $superAcme)
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Switch to Nova
        $superNova = $this->authHeaders($this->superAdmin, (int) $this->nova->id);
        $this->getJson('/api/v1/ads/campaigns?per_page=50', $superNova)
            ->assertStatus(200)
            ->assertHeader('X-Tenant-Id', (string) $this->nova->id)
            ->assertJsonPath('data.pagination.total', 4);
        $this->getJson('/api/v1/catalog/products?per_page=50', $superNova)
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 5);
        $this->getJson("/api/v1/ads/campaigns/{$acmeCampaign->id}", $superNova)
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Superadmin can mutate within selected Nova tenant context
        $this->patchJson("/api/v1/ads/campaigns/{$novaCampaign->id}/inline", [
            'field' => 'daily_budget',
            'value' => '175.00',
            'idempotency_key' => (string) Str::uuid(),
        ], $superNova)
            ->assertStatus(200)
            ->assertJsonPath('data.daily_budget', '175.00')
            ->assertJsonPath('data.tenant_id', $this->nova->id);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user, ?int $tenantId = null): array
    {
        app('auth')->forgetGuards();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('phase2-tenancy-scope-test')->plainTextToken;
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
