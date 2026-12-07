<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Export\AdExportDatasetBuilder;
use App\Domain\Export\AdExportWriterFactory;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantRoleProvisioner;
use App\Jobs\GenerateAdExportJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdDailyMetric;
use App\Models\AdPlatform;
use App\Models\AsyncTask;
use App\Models\DssLineItem;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\StoreDailySale;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use ZipArchive;

class DssAndUnifiedAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private AdPlatform $walmart;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

    private AdAccount $acc1003;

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
        $this->walmart = AdPlatform::query()->where('code', 'walmart_connect')->firstOrFail();

        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach (AdAccount::withoutGlobalScopes()->pluck('id') as $accountId) {
            $limiter->reset((int) $accountId);
        }
    }

    public function test_dss_campaign_and_dss_display_creative_spec_validation_submit_and_review(): void
    {
        // 1. DSS campaign rejects non-audience targeting_type & enforces min daily ($25) / total ($50) budgets
        $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Invalid Targeting DSS',
            'campaign_type' => 'dss',
            'targeting_type' => 'manual',
            'daily_budget' => '50.00',
            'total_budget' => '500.00',
            'start_date' => '2026-12-06',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Below Min Daily DSS',
            'campaign_type' => 'dss',
            'daily_budget' => '24.99',
            'total_budget' => '100.00',
            'start_date' => '2026-12-06',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Below Min Total DSS',
            'campaign_type' => 'dss',
            'daily_budget' => '25.00',
            'total_budget' => '49.99',
            'start_date' => '2026-12-06',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Omitting targeting_type defaults to 'audience' for campaign_type='dss'
        $createDssCampaign = $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Acme Winter Bedding DSS Campaign',
            'campaign_type' => 'dss',
            'daily_budget' => '100.00',
            'total_budget' => '2000.00',
            'start_date' => '2026-12-06',
        ]);

        $createDssCampaign->assertStatus(201)
            ->assertJsonPath('data.campaign_type', 'dss')
            ->assertJsonPath('data.targeting_type', 'audience')
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.dss_line_items_count', 0);

        $dssCampaignId = (int) $createDssCampaign->json('data.id');

        // 2. dss_display creative validation: valid 300x250 & 728x90 pass and approve; unsupported sizes/HTTP/claims fail submit
        $valid300x250 = $this->postAs($this->acmeOperator, '/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => $dssCampaignId,
            'creative_type' => 'dss_display',
            'name' => 'Winter Bedding Medium Rectangle',
            'headline' => 'Restful Nights With Memory Foam',
            'brand_name' => 'Acme Home',
            'media_url' => 'https://cdn.acmecommerce.example/dss/winter-300x250.png',
            'click_url' => 'https://www.walmart.com/brand/acme-home',
            'media_meta' => [
                'width' => 300,
                'height' => 250,
                'file_size_kb' => 180,
                'format' => 'png',
            ],
        ]);

        $valid300x250->assertStatus(201)
            ->assertJsonPath('data.creative_type', 'dss_display')
            ->assertJsonPath('data.spec_valid', true);
        $creative300Id = (int) $valid300x250->json('data.id');

        $this->postAs($this->acmeOperator, "/api/v1/ads/creatives/{$creative300Id}/submit")
            ->assertStatus(200)
            ->assertJsonPath('data.review_status', 'pending_review');
        $this->postAs($this->acmeOperator, "/api/v1/ads/creatives/{$creative300Id}/mock-review", ['decision' => 'approved'])
            ->assertStatus(200)
            ->assertJsonPath('data.review_status', 'approved');

        $valid728x90 = $this->postAs($this->acmeOperator, '/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => $dssCampaignId,
            'creative_type' => 'dss_display',
            'name' => 'Winter Bedding Leaderboard',
            'headline' => 'Cooling Sleep Essentials',
            'brand_name' => 'Acme Home',
            'media_url' => 'https://cdn.acmecommerce.example/dss/winter-728x90.webp',
            'click_url' => 'https://www.walmart.com/brand/acme-home/sleep',
            'media_meta' => [
                'width' => 728,
                'height' => 90,
                'file_size_kb' => 240,
                'format' => 'webp',
            ],
        ]);

        $valid728x90->assertStatus(201)
            ->assertJsonPath('data.spec_valid', true);
        $creative728Id = (int) $valid728x90->json('data.id');
        $this->postAs($this->acmeOperator, "/api/v1/ads/creatives/{$creative728Id}/submit")->assertStatus(200);
        $this->postAs($this->acmeOperator, "/api/v1/ads/creatives/{$creative728Id}/mock-review", ['decision' => 'approved'])->assertStatus(200);

        // Failing dss_display cases: unsupported size 123x456, http URL, prohibited #1 claim, oversized file
        $badDisplay = $this->postAs($this->acmeOperator, '/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => $dssCampaignId,
            'creative_type' => 'dss_display',
            'name' => 'Invalid DSS Display',
            'headline' => '#1 Best Seller Pillow',
            'brand_name' => 'Acme Home',
            'media_url' => 'http://insecure.example/dss/bad.png',
            'click_url' => 'https://www.walmart.com/brand/acme-home',
            'media_meta' => [
                'width' => 123,
                'height' => 456,
                'file_size_kb' => 6000,
                'format' => 'png',
            ],
        ]);

        $badDisplay->assertStatus(201)
            ->assertJsonPath('data.spec_valid', false);

        $checks = collect((array) $badDisplay->json('data.spec_checks'))->keyBy('key');
        $this->assertFalse((bool) $checks->get('prohibited_claims')['passed']);
        $this->assertFalse((bool) $checks->get('https_urls')['passed']);
        $this->assertFalse((bool) $checks->get('resolution')['passed']);
        $this->assertFalse((bool) $checks->get('file_size')['passed']);

        $badId = (int) $badDisplay->json('data.id');
        $this->postAs($this->acmeOperator, "/api/v1/ads/creatives/{$badId}/submit")
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);
    }

    public function test_dss_line_items_crud_inline_retry_batch_approval_interception_and_isolation(): void
    {
        $dssCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-DSS-01')->firstOrFail();
        $spCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $dssCreative = AdCreative::withoutGlobalScopes()->where('seed_key', 'seed-creative-acme-dss-01')->firstOrFail();
        $sbCreative = AdCreative::withoutGlobalScopes()->where('seed_key', 'seed-creative-acme-sb-approved')->firstOrFail();
        $otherAccCreative = AdCreative::withoutGlobalScopes()->where('seed_key', 'seed-creative-acme-dss-03')->firstOrFail();

        $dli01 = DssLineItem::withoutGlobalScopes()->where('external_id', 'DLI-ACME-01')->firstOrFail();
        $dli02 = DssLineItem::withoutGlobalScopes()->where('external_id', 'DLI-ACME-02')->firstOrFail();
        $dli03 = DssLineItem::withoutGlobalScopes()->where('external_id', 'DLI-ACME-03')->firstOrFail();
        $novaDli = DssLineItem::withoutGlobalScopes()->where('external_id', 'DLI-NOVA-01')->firstOrFail();

        // 1. Validation rejections on store
        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $spCampaign->id,
            'name' => 'Wrong Campaign Type',
            'cpm_bid' => '6.0000',
            'budget' => '500.00',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $dssCampaign->id,
            'creative_id' => $sbCreative->id,
            'name' => 'Non-DSS Creative',
            'cpm_bid' => '6.0000',
            'budget' => '500.00',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $dssCampaign->id,
            'creative_id' => $otherAccCreative->id,
            'name' => 'Wrong Account Creative',
            'cpm_bid' => '6.0000',
            'budget' => '500.00',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $dssCampaign->id,
            'name' => 'Below Min CPM Bid',
            'cpm_bid' => '1.9999',
            'budget' => '500.00',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $dssCampaign->id,
            'name' => 'Below Min Budget',
            'cpm_bid' => '5.0000',
            'budget' => '49.99',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $dssCampaign->id,
            'name' => 'Invalid Placement Slot',
            'cpm_bid' => '5.0000',
            'budget' => '100.00',
            'placement_slots' => ['invalid_slot'],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // 2. CRUD: index, store, show, update, inline, retry-sync, batch, delete
        $listResp = $this->getAs($this->acmeOperator, '/api/v1/ads/dss/line-items?placement_slot=homepage_hero&sort_by=cpm&sort_dir=desc')
            ->assertStatus(200);
        $this->assertSame(1, (int) $listResp->json('data.pagination.total'));
        $this->assertSame('DLI-ACME-01', $listResp->json('data.items.0.external_id'));
        $this->assertNotNull($listResp->json('data.items.0.metrics.cpm'));

        $createResp = $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $dssCampaign->id,
            'creative_id' => $dssCreative->id,
            'name' => 'Q4 Cart Abandoner Hero Display',
            'cpm_bid' => '8.2500',
            'budget' => '500.00',
            'audience_segments' => ['cart_abandoners_30d', 'repeat_home_buyers'],
            'placement_slots' => ['homepage_hero', 'item_page_display'],
        ]);

        $createResp->assertStatus(201)
            ->assertJsonPath('data.billing_model', 'cpm')
            ->assertJsonPath('data.cpm_bid', '8.2500')
            ->assertJsonPath('data.budget', '500.00')
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.creative_review_status', 'approved');
        $newDliId = (int) $createResp->json('data.id');

        $this->getAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$newDliId}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $newDliId)
            ->assertJsonPath('data.audience_segments.0', 'cart_abandoners_30d');

        // Small update below approval threshold -> 200
        $this->putAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$newDliId}", [
            'name' => 'Q4 Cart Abandoner Hero Display v2',
            'cpm_bid' => '8.7500',
            'budget' => '550.00',
            'placement_slots' => ['homepage_hero', 'category_banner'],
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Q4 Cart Abandoner Hero Display v2')
            ->assertJsonPath('data.cpm_bid', '8.7500')
            ->assertJsonPath('data.budget', '550.00');

        // Inline update + simulated reject -> failed, then retry-sync -> synced
        $this->patchAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$newDliId}/inline", [
            'field' => 'status',
            'value' => 'paused',
            'idempotency_key' => (string) Str::uuid(),
        ], [
            'X-Mock-Fault' => 'reject',
        ])->assertStatus(200)->assertJsonPath('data.sync_state', 'failed');

        $this->postAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$newDliId}/retry-sync")
            ->assertStatus(200)
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.sync_error', null);

        // Seeded failed DLI-ACME-02 recovers via retry-sync
        $this->postAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$dli02->id}/retry-sync")
            ->assertStatus(200)
            ->assertJsonPath('data.sync_state', 'synced');

        // Batch CPM bid percentage & budget fixed adjustments
        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items/batch', [
            'ids' => [$newDliId],
            'action' => 'adjust_cpm_bid_pct',
            'value_type' => 'percent',
            'value' => 10,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200)->assertJsonPath('data.succeeded', 1);
        $this->assertSame('9.6250', (string) DssLineItem::withoutGlobalScopes()->findOrFail($newDliId)->cpm_bid);

        $this->postAs($this->acmeOperator, '/api/v1/ads/dss/line-items/batch', [
            'ids' => [$newDliId],
            'action' => 'adjust_budget_fixed',
            'value_type' => 'delta_fixed',
            'value' => '50.00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200)->assertJsonPath('data.succeeded', 1);
        $this->assertSame('600.00', (string) DssLineItem::withoutGlobalScopes()->findOrFail($newDliId)->budget);

        // 3. Sensitive budget increase approval interception on DSS line item -> 202 pending_approval -> approve executes!
        $interceptDss = $this->patchAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$dli01->id}/inline", [
            'field' => 'budget',
            'value' => '4500.00',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $interceptDss->assertStatus(202)
            ->assertJsonPath('data.approval_required', true)
            ->assertJsonPath('data.execution_status', 'pending_approval')
            ->assertJsonPath('data.approval_request.payload.entity_type', 'dss_line_item')
            ->assertJsonPath('data.approval_request.payload.entity_id', (int) $dli01->id);

        $this->assertSame('3600.00', (string) $dli01->fresh()?->budget);

        $dssApprovalId = (int) $interceptDss->json('data.approval_request.id');
        $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$dssApprovalId}/approve", [
            'decision_note' => 'Approved Q4 DSS budget scale',
        ])->assertStatus(200)->assertJsonPath('data.status', 'executed');

        $this->assertSame('4500.00', (string) $dli01->fresh()?->budget);
        $this->assertSame('synced', $dli01->fresh()?->sync_state);

        // Delete newly created DSS line item
        $this->deleteAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$newDliId}")->assertStatus(200);
        $this->getAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$newDliId}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // 4. Tenant isolation (40401) & AdDataScope / RBAC (40301)
        $this->getAs($this->acmeAdmin, "/api/v1/ads/dss/line-items/{$novaDli->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        $this->patchAs($this->acmeAdmin, "/api/v1/ads/dss/line-items/{$novaDli->id}/inline", [
            'field' => 'status',
            'value' => 'paused',
        ])->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Operator (WM-ACC-1001) blocked from WM-ACC-1003 DLI-ACME-03 -> 40301
        $this->getAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$dli03->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Analyst can list/view DSS line items (200), blocked from all mutations (40301)
        $this->getAs($this->acmeAnalyst, '/api/v1/ads/dss/line-items')->assertStatus(200);
        $this->getAs($this->acmeAnalyst, "/api/v1/ads/dss/line-items/{$dli03->id}")->assertStatus(200);
        $this->postAs($this->acmeAnalyst, '/api/v1/ads/dss/line-items', [
            'campaign_id' => $dssCampaign->id,
            'name' => 'Analyst Blocked',
            'cpm_bid' => '5.0000',
            'budget' => '100.00',
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->patchAs($this->acmeAnalyst, "/api/v1/ads/dss/line-items/{$dli01->id}/inline", [
            'field' => 'status',
            'value' => 'paused',
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->postAs($this->acmeAnalyst, '/api/v1/ads/dss/line-items/batch', [
            'ids' => [$dli01->id],
            'action' => 'pause',
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_consolidated_analytics_cpm_bcmath_precision_drilldown_quadrant_and_dss_export(): void
    {
        Storage::fake('local');
        Queue::fake();

        $calc = app(MetricsCalculator::class);

        // 1. Consolidated Dashboard KPI (SP + SB + SV + DSS) keeps 8 KPI cards and exposes CPM
        $allKpi = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/kpi?date_from=2026-11-07&date_to=2026-12-06')
            ->assertStatus(200)
            ->assertJsonCount(8, 'data.kpis');

        $dssKpi = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/kpi?date_from=2026-11-07&date_to=2026-12-06&campaign_type=dss')
            ->assertStatus(200)
            ->assertJsonCount(8, 'data.kpis');
        $spKpi = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/kpi?date_from=2026-11-07&date_to=2026-12-06&campaign_type=sponsored_products')->assertStatus(200);
        $sbKpi = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/kpi?date_from=2026-11-07&date_to=2026-12-06&campaign_type=sponsored_brands')->assertStatus(200);
        $svKpi = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/kpi?date_from=2026-11-07&date_to=2026-12-06&campaign_type=sponsored_videos')->assertStatus(200);

        $sumSpendByType = bcadd(
            bcadd((string) $spKpi->json('data.current.spend'), (string) $sbKpi->json('data.current.spend'), 2),
            bcadd((string) $svKpi->json('data.current.spend'), (string) $dssKpi->json('data.current.spend'), 2),
            2,
        );
        $this->assertSame(0, bccomp((string) $allKpi->json('data.current.spend'), $sumSpendByType, 2));

        $expectedDssCpm = $calc->divide(
            bcmul((string) $dssKpi->json('data.current.spend'), '1000', 2),
            (string) $dssKpi->json('data.current.impressions'),
            4,
        );
        $this->assertSame($expectedDssCpm, (string) $dssKpi->json('data.current.cpm'));
        $this->assertArrayHasKey('cpm', (array) $dssKpi->json('data.changes'));

        // Trends for campaign_type=dss also computes CPM across series & totals
        $dssTrends = $this->getAs($this->acmeAdmin, '/api/v1/dashboard/trends?date_from=2026-12-04&date_to=2026-12-06&granularity=day&campaign_type=dss')
            ->assertStatus(200);
        $dec05Bucket = (array) $dssTrends->json('data.series.1');
        $this->assertSame(
            $calc->divide(bcmul((string) $dec05Bucket['spend'], '1000', 2), (string) $dec05Bucket['impressions'], 4),
            (string) $dec05Bucket['cpm'],
        );

        // 2. Drilldown campaign -> dss_line_item (and non-DSS campaign -> ad_group), plus sorting by cpm
        $cmpDrill = $this->getAs($this->acmeAdmin, '/api/v1/analytics/drilldown?level=campaign')->assertStatus(200);
        $dssCmpRow = collect((array) $cmpDrill->json('data.items'))->firstWhere('code', 'CMP-ACME-DSS-01');
        $spCmpRow = collect((array) $cmpDrill->json('data.items'))->firstWhere('code', 'CMP-ACME-1001');
        $this->assertSame('dss_line_item', $dssCmpRow['next_level'] ?? null);
        $this->assertSame('ad_group', $spCmpRow['next_level'] ?? null);

        $dssCampaign01 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-DSS-01')->firstOrFail();
        $dliDrill = $this->getAs(
            $this->acmeAdmin,
            "/api/v1/analytics/drilldown?level=dss_line_item&campaign_id={$dssCampaign01->id}&sort_by=cpm&sort_dir=desc",
        )->assertStatus(200)
            ->assertJsonPath('data.level', 'dss_line_item')
            ->assertJsonPath('data.next_level', null)
            ->assertJsonPath('data.pagination.total', 2);

        $drillItems = (array) $dliDrill->json('data.items');
        $this->assertGreaterThanOrEqual(0, bccomp((string) $drillItems[0]['metrics']['cpm'], (string) $drillItems[1]['metrics']['cpm'], 4));
        foreach ($drillItems as $dItem) {
            $m = (array) $dItem['metrics'];
            $this->assertSame($calc->divide(bcmul((string) $m['spend'], '1000', 2), (string) $m['impressions'], 4), (string) $m['cpm']);
        }

        // 3. Quadrant with entity_type=dss_line_item
        $this->getAs($this->acmeAdmin, '/api/v1/analytics/quadrant?entity_type=dss_line_item&mode=spend_roas')
            ->assertStatus(200)
            ->assertJsonPath('data.entity_type', 'dss_line_item')
            ->assertJsonCount(4, 'data.items');

        $cpmQuad = $this->getAs($this->acmeAdmin, '/api/v1/analytics/quadrant?entity_type=dss_line_item&x_metric=spend&y_metric=cpm')
            ->assertStatus(200)
            ->assertJsonPath('data.y_metric', 'cpm')
            ->assertJsonPath('data.higher_y_is_better', false);
        $this->assertNotEmpty($cpmQuad->json('data.items'));

        // 4. Isolated exact BCMath CPM half-up boundary test (100.01 * 1000 / 200000 = 0.50005 -> 0.5001)
        $cpmTenant = Tenant::query()->create([
            'code' => 'cpm_precision_tenant',
            'name' => 'CPM Precision Tenant',
            'status' => 'active',
            'default_currency' => 'USD',
            'default_timezone' => 'UTC',
        ]);
        app(TenantRoleProvisioner::class)->provisionDefaults($cpmTenant);

        /** @var User $cpmAdmin */
        $cpmAdmin = User::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $cpmTenant->id,
            'name' => 'CPM Admin',
            'email' => 'admin@cpmprecision.test',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => Carbon::now('UTC'),
            'is_platform_admin' => false,
            'status' => 'active',
        ]);
        app(TenantContext::class)->runInTenant((int) $cpmTenant->id, static function () use ($cpmAdmin): void {
            $cpmAdmin->syncRoles(['tenant_admin']);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $cpmStore = Store::withoutGlobalScopes()->create([
            'tenant_id' => $cpmTenant->id,
            'platform_id' => $this->walmart->id,
            'code' => 'CPM-US-01',
            'name' => 'CPM Store',
            'marketplace' => 'US',
            'seller_type' => '3p_seller',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'status' => 'active',
        ]);

        $cpmAccount = AdAccount::withoutGlobalScopes()->create([
            'tenant_id' => $cpmTenant->id,
            'platform_id' => $this->walmart->id,
            'store_id' => $cpmStore->id,
            'external_id' => 'CPM-ACC-01',
            'name' => 'CPM Account',
            'account_type' => '3p_seller',
            'marketplace' => 'US',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'status' => 'active',
        ]);

        $cpmCampaign = AdCampaign::withoutGlobalScopes()->create([
            'tenant_id' => $cpmTenant->id,
            'platform_id' => $this->walmart->id,
            'ad_account_id' => $cpmAccount->id,
            'external_id' => 'CPM-CMP-01',
            'name' => 'CPM Precision DSS Campaign',
            'campaign_type' => 'dss',
            'targeting_type' => 'audience',
            'status' => 'enabled',
            'daily_budget' => '150.00',
            'total_budget' => '3000.00',
            'start_date' => '2026-12-01',
            'sync_state' => 'synced',
        ]);

        $cpmLineItem = DssLineItem::withoutGlobalScopes()->create([
            'tenant_id' => $cpmTenant->id,
            'ad_account_id' => $cpmAccount->id,
            'campaign_id' => $cpmCampaign->id,
            'external_id' => 'CPM-DLI-01',
            'name' => 'Half-Up Boundary Line Item',
            'billing_model' => 'cpm',
            'cpm_bid' => '5.0000',
            'budget' => '1000.00',
            'audience_segments' => ['in_market_home_bedding'],
            'placement_slots' => ['homepage_hero'],
            'status' => 'enabled',
            'sync_state' => 'synced',
        ]);

        $metricDate = '2026-12-28';
        StoreDailySale::withoutGlobalScopes()->create([
            'tenant_id' => $cpmTenant->id,
            'store_id' => $cpmStore->id,
            'metric_date' => $metricDate,
            'currency' => 'USD',
            'total_sales' => '1000.00',
            'total_orders' => 10,
            'organic_sales' => '600.00',
        ]);

        foreach ([['account', $cpmAccount->id], ['campaign', $cpmCampaign->id], ['dss_line_item', $cpmLineItem->id]] as [$eType, $eId]) {
            AdDailyMetric::withoutGlobalScopes()->create([
                'tenant_id' => $cpmTenant->id,
                'platform_id' => $this->walmart->id,
                'account_id' => $cpmAccount->id,
                'metric_date' => $metricDate,
                'entity_type' => $eType,
                'entity_id' => $eId,
                'currency' => 'USD',
                'impressions' => 200000,
                'clicks' => 1000,
                'spend' => '100.01',
                'advertised_sales_14d' => '250.00',
                'other_sales_14d' => '50.00',
                'sales_14d' => '300.00',
                'orders_14d' => 8,
                'units_14d' => 10,
            ]);
        }

        // 100.01 * 1000 / 200000 = 0.50005 -> half-up = 0.5001 across all 4 endpoints
        $this->getAs($cpmAdmin, "/api/v1/ads/dss/line-items?date_from={$metricDate}&date_to={$metricDate}")
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.metrics.cpm', '0.5001');
        $this->getAs($cpmAdmin, "/api/v1/dashboard/kpi?date_from={$metricDate}&date_to={$metricDate}")
            ->assertStatus(200)
            ->assertJsonPath('data.current.cpm', '0.5001');
        $this->getAs($cpmAdmin, "/api/v1/dashboard/trends?date_from={$metricDate}&date_to={$metricDate}&granularity=day")
            ->assertStatus(200)
            ->assertJsonPath('data.totals.cpm', '0.5001')
            ->assertJsonPath('data.series.0.cpm', '0.5001');
        $this->getAs($cpmAdmin, "/api/v1/analytics/drilldown?level=dss_line_item&date_from={$metricDate}&date_to={$metricDate}")
            ->assertStatus(200)
            ->assertJsonPath('data.summary.cpm', '0.5001')
            ->assertJsonPath('data.items.0.metrics.cpm', '0.5001');

        // 5. OpenSpout CSV & XLSX export for dataset='dss_line_items' with AdDataScope & CPM column
        $opCsvTaskId = $this->createAndRunExportTask($this->acmeOperator, [
            'dataset' => 'dss_line_items',
            'format' => 'csv',
            'attribution_window' => '14d',
            'display_currency' => 'USD',
        ]);
        $opCsvTask = AsyncTask::withoutGlobalScopes()->findOrFail($opCsvTaskId);
        $this->assertSame('completed', $opCsvTask->status);
        $this->assertSame(2, (int) $opCsvTask->total_rows); // Only WM-ACC-1001 (DLI-ACME-01 & DLI-ACME-02)

        $csvRaw = $this->getRawAs($this->acmeOperator, "/api/v1/tasks/{$opCsvTaskId}/download")->assertStatus(200)->streamedContent();
        $csvRows = $this->parseCsvWithBom($csvRaw);
        $this->assertCount(3, $csvRows);
        $csvHeaders = $csvRows[0];
        $this->assertContains('CPM Bid', $csvHeaders);
        $this->assertContains('CPM', $csvHeaders);
        $this->assertContains('Billing Model', $csvHeaders);

        $extIdx = array_search('External ID', $csvHeaders, true);
        $cpmIdx = array_search('CPM', $csvHeaders, true);
        $spendIdx = array_search('Spend', $csvHeaders, true);
        $impIdx = array_search('Impressions', $csvHeaders, true);
        $this->assertIsInt($extIdx);
        $this->assertIsInt($cpmIdx);
        $this->assertIsInt($spendIdx);
        $this->assertIsInt($impIdx);

        foreach (array_slice($csvRows, 1) as $row) {
            $this->assertContains($row[$extIdx], ['DLI-ACME-01', 'DLI-ACME-02']);
            $this->assertSame(
                $calc->divide(bcmul((string) $row[$spendIdx], '1000', 2), (string) $row[$impIdx], 4),
                (string) $row[$cpmIdx],
            );
        }

        // Admin XLSX export covers all 4 Acme DSS line items
        $adminXlsxTaskId = $this->createAndRunExportTask($this->acmeAdmin, [
            'dataset' => 'dss_line_items',
            'format' => 'xlsx',
            'attribution_window' => '14d',
            'display_currency' => 'USD',
        ]);
        $xlsxTask = AsyncTask::withoutGlobalScopes()->findOrFail($adminXlsxTaskId);
        $this->assertSame(4, (int) $xlsxTask->total_rows);

        $xlsxBytes = $this->getRawAs($this->acmeAdmin, "/api/v1/tasks/{$adminXlsxTaskId}/download")->assertStatus(200)->streamedContent();
        $tempXlsx = sys_get_temp_dir().'/dss_export_verify_'.Str::uuid().'.xlsx';
        file_put_contents($tempXlsx, $xlsxBytes);

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tempXlsx) === true);
            $this->assertNotFalse($zip->locateName('xl/worksheets/sheet1.xml'));
            $zip->close();

            $reader = new XlsxReader;
            $reader->open($tempXlsx);
            $xlsxRows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $xlsxRows[] = $row->toArray();
                }
                break;
            }
            $reader->close();

            $this->assertCount(5, $xlsxRows);
            $xlsxHeaders = array_map(static fn (mixed $v): string => (string) $v, $xlsxRows[0]);
            $this->assertContains('CPM', $xlsxHeaders);
            $this->assertContains('CPM Bid', $xlsxHeaders);
        } finally {
            @unlink($tempXlsx);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createAndRunExportTask(User $user, array $payload): int
    {
        $resp = $this->postAs($user, '/api/v1/exports', $payload, [
            'X-Idempotency-Key' => 'dss-export-'.Str::uuid(),
        ]);
        $resp->assertStatus(202);
        $taskId = (int) $resp->json('data.id');

        (new GenerateAdExportJob($taskId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(AdExportDatasetBuilder::class),
            app(AdExportWriterFactory::class),
        );

        return $taskId;
    }

    /**
     * @return list<list<string>>
     */
    private function parseCsvWithBom(string $raw): array
    {
        $withoutBom = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $lines = preg_split("/\r\n|\n|\r/", trim($withoutBom));
        if (! is_array($lines)) {
            return [];
        }

        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $parsed = str_getcsv($line);
            $rows[] = array_map(static fn (mixed $v): string => (string) ($v ?? ''), $parsed);
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('phase5-dss-analytics-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function getAs(User $user, string $uri, array $extraHeaders = []): TestResponse
    {
        return $this->getJson($uri, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function getRawAs(User $user, string $uri, array $extraHeaders = []): TestResponse
    {
        return $this->get($uri, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $extraHeaders
     */
    private function postAs(User $user, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->postJson($uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $extraHeaders
     */
    private function putAs(User $user, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->putJson($uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $extraHeaders
     */
    private function patchAs(User $user, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->patchJson($uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $extraHeaders
     */
    private function deleteAs(User $user, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->deleteJson($uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
    }
}
