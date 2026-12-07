<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Ads\CreativeReviewService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdPlatform;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\DataPermissionScope;
use App\Models\Department;
use App\Models\DssLineItem;
use App\Models\ReconciliationLog;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class Phase5EnterpriseDssSeeder extends Seeder
{
    private const string START_DATE = '2026-09-08';

    private const int DAYS = 90;

    private const string SEED_TIMESTAMP = '2026-12-06 00:00:00';

    public function run(): void
    {
        $tenantContext = app(TenantContext::class);
        $dataScopeResolver = app(DataScopeResolver::class);
        $creativeReviewService = app(CreativeReviewService::class);

        $tenantContext->runWithoutTenantScope(function () use ($dataScopeResolver, $creativeReviewService): void {
            $dataScopeResolver->withoutAdDataScope(function () use ($creativeReviewService): void {
                $this->seedAll($creativeReviewService);
            });
        });
    }

    private function seedAll(CreativeReviewService $creativeReviewService): void
    {
        $walmart = AdPlatform::query()->where('code', 'walmart_connect')->firstOrFail();
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();

        $us1pTeam = Department::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $acme->id)
            ->where('name', 'US 1P Brand Team')
            ->firstOrFail();

        $accounts = [
            'WM-ACC-1001' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1001')->firstOrFail(),
            'WM-ACC-1003' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1003')->firstOrFail(),
            'NOVA-ACC-2001' => AdAccount::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'NOVA-ACC-2001')->firstOrFail(),
        ];

        $existingCampaigns = [
            'CMP-ACME-1001' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1001')->firstOrFail(),
            'CMP-ACME-1002' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1002')->firstOrFail(),
            'CMP-ACME-1003' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1003')->firstOrFail(),
            'CMP-ACME-1006' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1006')->firstOrFail(),
            'CMP-NOVA-2001' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'CMP-NOVA-2001')->firstOrFail(),
        ];

        $pendingRuleRun = AutomationRuleRun::withoutGlobalScopes()
            ->where('tenant_id', $acme->id)
            ->where('seed_key', 'seed-run-acme-pending-approval')
            ->firstOrFail();

        $pendingRule = AutomationRule::withoutGlobalScopes()
            ->withTrashed()
            ->findOrFail($pendingRuleRun->rule_id);

        $dssCampaigns = $this->seedDssCampaigns($walmart, $accounts);
        $dssCreatives = $this->seedDssCreatives($acme, $nova, $accounts, $dssCampaigns, $creativeReviewService);
        $dssLineItems = $this->seedDssLineItems($accounts, $dssCampaigns, $dssCreatives);

        DB::transaction(function () use ($accounts, $dssCampaigns, $dssLineItems): void {
            $this->seedDssMetricsAndAccountRollups($accounts, $dssCampaigns, $dssLineItems);
        });

        $approvals = $this->seedApprovalRequests(
            $acme,
            $nova,
            $acmeAdmin,
            $acmeOperator,
            $novaAdmin,
            $accounts,
            $existingCampaigns,
            $pendingRule,
            $pendingRuleRun,
        );

        $this->seedReconciliationLogs(
            $acme,
            $nova,
            $accounts,
            $existingCampaigns,
            $dssCampaigns,
            $dssLineItems,
        );

        $this->seedExternalSyncAnnotations(
            $accounts,
            $existingCampaigns,
            $dssLineItems,
        );

        $this->seedFineGrainedDataScope(
            $acme,
            $us1pTeam,
            $accounts['WM-ACC-1003'],
            $existingCampaigns['CMP-ACME-1006'],
            $dssCampaigns['CMP-ACME-DSS-02'],
        );

        $this->seedAuditLogs(
            $acme,
            $acmeOperator,
            $existingCampaigns['CMP-ACME-1001'],
            $dssCampaigns['CMP-ACME-DSS-02'],
            $approvals['seed-approval-acme-pending-budget'],
        );
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @return array<string, AdCampaign>
     */
    private function seedDssCampaigns(AdPlatform $platform, array $accounts): array
    {
        $definitions = [
            [
                'account' => 'WM-ACC-1001',
                'external_id' => 'CMP-ACME-DSS-01',
                'name' => 'Acme Home Q4 Display Awareness',
                'status' => 'enabled',
                'daily_budget' => '240.00',
                'total_budget' => '7200.00',
                'budget_rollover' => false,
                'start_date' => self::START_DATE,
                'sync_state' => 'synced',
                'last_synced_at' => self::SEED_TIMESTAMP,
                'external_updated_at' => self::SEED_TIMESTAMP,
                'extra_attributes' => [
                    'billing_model' => 'cpm',
                    'bidding_strategy' => 'audience_cpm',
                    'externally_modified' => false,
                ],
            ],
            [
                'account' => 'WM-ACC-1003',
                'external_id' => 'CMP-ACME-DSS-02',
                'name' => 'Acme Pro 1P Holiday Display',
                'status' => 'enabled',
                'daily_budget' => '350.00',
                'total_budget' => '10500.00',
                'budget_rollover' => true,
                'start_date' => self::START_DATE,
                'sync_state' => 'synced',
                'last_synced_at' => '2026-12-06 10:15:00',
                'external_updated_at' => '2026-12-06 10:15:00',
                'extra_attributes' => [
                    'billing_model' => 'cpm',
                    'bidding_strategy' => 'audience_cpm',
                    'externally_modified' => true,
                    'external_updated_at' => '2026-12-06T10:15:00Z',
                    'last_reconciled_at' => '2026-12-06T10:20:05Z',
                    'external_change_summary' => [
                        'fields' => ['daily_budget'],
                        'before' => ['daily_budget' => '300.00'],
                        'after' => ['daily_budget' => '350.00'],
                        'detected_at' => '2026-12-06T10:20:05Z',
                        'source' => 'Walmart Ad Center',
                    ],
                ],
            ],
            [
                'account' => 'NOVA-ACC-2001',
                'external_id' => 'CMP-NOVA-DSS-01',
                'name' => 'Nova Personal Care Display Retargeting',
                'status' => 'enabled',
                'daily_budget' => '180.00',
                'total_budget' => '5400.00',
                'budget_rollover' => false,
                'start_date' => self::START_DATE,
                'sync_state' => 'synced',
                'last_synced_at' => self::SEED_TIMESTAMP,
                'external_updated_at' => self::SEED_TIMESTAMP,
                'extra_attributes' => [
                    'billing_model' => 'cpm',
                    'bidding_strategy' => 'retargeting_cpm',
                    'externally_modified' => false,
                ],
            ],
        ];

        $seeded = [];

        foreach ($definitions as $def) {
            $account = $accounts[$def['account']];

            /** @var AdCampaign $campaign */
            $campaign = AdCampaign::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'ad_account_id' => $account->id,
                    'external_id' => $def['external_id'],
                ],
                [
                    'tenant_id' => $account->tenant_id,
                    'platform_id' => $platform->id,
                    'name' => $def['name'],
                    'campaign_type' => 'dss',
                    'targeting_type' => 'audience',
                    'status' => $def['status'],
                    'daily_budget' => $def['daily_budget'],
                    'total_budget' => $def['total_budget'],
                    'budget_rollover' => $def['budget_rollover'],
                    'start_date' => $def['start_date'],
                    'end_date' => null,
                    'sync_state' => $def['sync_state'],
                    'sync_error' => null,
                    'last_synced_at' => $def['last_synced_at'],
                    'external_updated_at' => $def['external_updated_at'],
                    'extra_attributes' => $def['extra_attributes'],
                    'deleted_at' => null,
                ],
            );

            $seeded[$def['external_id']] = $campaign;
        }

        return $seeded;
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $dssCampaigns
     * @return array<string, AdCreative>
     */
    private function seedDssCreatives(
        Tenant $acme,
        Tenant $nova,
        array $accounts,
        array $dssCampaigns,
        CreativeReviewService $creativeReviewService,
    ): array {
        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-dss-01',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $dssCampaigns['CMP-ACME-DSS-01']->id,
                'creative_type' => 'dss_display',
                'name' => 'Acme Home Bedding Medium Rectangle 300x250',
                'headline' => 'Cooling Sleep Comfort for Every Bedroom',
                'brand_name' => 'Acme Home',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-home-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/dss-acme-home-300x250.png',
                'media_meta' => [
                    'width' => 300,
                    'height' => 250,
                    'file_size_kb' => 185,
                    'format' => 'png',
                    'mime_type' => 'image/png',
                ],
                'click_url' => 'https://www.walmart.com/brand/acme-home-bedding',
                'submitted_at' => '2026-12-01 09:00:00',
                'reviewed_at' => '2026-12-01 15:00:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-dss-02',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $dssCampaigns['CMP-ACME-DSS-01']->id,
                'creative_type' => 'dss_display',
                'name' => 'Acme Home Bedding Leaderboard 728x90',
                'headline' => 'Ergonomic Pillows and Cooling Blankets',
                'brand_name' => 'Acme Home',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-home-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/dss-acme-home-728x90.png',
                'media_meta' => [
                    'width' => 728,
                    'height' => 90,
                    'file_size_kb' => 142,
                    'format' => 'png',
                    'mime_type' => 'image/png',
                ],
                'click_url' => 'https://www.walmart.com/brand/acme-home-bedding',
                'submitted_at' => '2026-12-02 10:00:00',
                'reviewed_at' => '2026-12-02 14:30:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-dss-03',
                'ad_account_id' => (int) $accounts['WM-ACC-1003']->id,
                'campaign_id' => (int) $dssCampaigns['CMP-ACME-DSS-02']->id,
                'creative_type' => 'dss_display',
                'name' => 'Acme Pro 1P Holiday Billboard 970x250',
                'headline' => 'Brushless Power Tools Ready for Job Sites',
                'brand_name' => 'Acme Pro',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-pro-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/dss-acme-pro-970x250.jpg',
                'media_meta' => [
                    'width' => 970,
                    'height' => 250,
                    'file_size_kb' => 420,
                    'format' => 'jpg',
                    'mime_type' => 'image/jpeg',
                ],
                'click_url' => 'https://www.walmart.com/brand/acme-pro-tools',
                'submitted_at' => '2026-12-03 08:30:00',
                'reviewed_at' => '2026-12-03 16:00:00',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-creative-nova-dss-01',
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'campaign_id' => (int) $dssCampaigns['CMP-NOVA-DSS-01']->id,
                'creative_type' => 'dss_display',
                'name' => 'Nova Oral Care Retargeting Tile 300x250',
                'headline' => 'Gentle Sonic Care for Daily Gum Health',
                'brand_name' => 'Nova Essentials',
                'logo_url' => 'https://cdn.novabrands.example/assets/nova-logo.png',
                'media_url' => 'https://cdn.novabrands.example/creatives/dss-nova-oral-300x250.png',
                'media_meta' => [
                    'width' => 300,
                    'height' => 250,
                    'file_size_kb' => 196,
                    'format' => 'png',
                    'mime_type' => 'image/png',
                ],
                'click_url' => 'https://www.walmart.com/brand/nova-essentials',
                'submitted_at' => '2026-12-03 11:00:00',
                'reviewed_at' => '2026-12-03 17:15:00',
            ],
        ];

        $seeded = [];

        foreach ($definitions as $def) {
            $specEval = $creativeReviewService->evaluateSpecs([
                'creative_type' => $def['creative_type'],
                'name' => $def['name'],
                'headline' => $def['headline'],
                'brand_name' => $def['brand_name'],
                'logo_url' => $def['logo_url'],
                'media_url' => $def['media_url'],
                'click_url' => $def['click_url'],
                'media_meta' => $def['media_meta'],
            ]);

            /** @var AdCreative $creative */
            $creative = AdCreative::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'ad_account_id' => $def['ad_account_id'],
                    'campaign_id' => $def['campaign_id'],
                    'creative_type' => $def['creative_type'],
                    'name' => $def['name'],
                    'headline' => $def['headline'],
                    'brand_name' => $def['brand_name'],
                    'logo_url' => $def['logo_url'],
                    'media_url' => $def['media_url'],
                    'media_meta' => $specEval['normalized_media_meta'],
                    'click_url' => $def['click_url'],
                    'review_status' => 'approved',
                    'rejection_reason' => null,
                    'submitted_at' => $def['submitted_at'],
                    'reviewed_at' => $def['reviewed_at'],
                    'deleted_at' => null,
                ],
            );

            $seeded[$def['seed_key']] = $creative;
        }

        return $seeded;
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $dssCampaigns
     * @param  array<string, AdCreative>  $dssCreatives
     * @return array<string, DssLineItem>
     */
    private function seedDssLineItems(array $accounts, array $dssCampaigns, array $dssCreatives): array
    {
        $definitions = [
            [
                'account' => 'WM-ACC-1001',
                'campaign' => 'CMP-ACME-DSS-01',
                'creative' => 'seed-creative-acme-dss-01',
                'external_id' => 'DLI-ACME-01',
                'name' => 'Acme Home Bedding - In-Market & Cart Abandoners 300x250',
                'cpm_bid' => '8.5000',
                'budget' => '3600.00',
                'audience_segments' => ['in_market_home_bedding', 'cart_abandoners_30d'],
                'placement_slots' => ['homepage_hero', 'category_banner'],
                'status' => 'enabled',
                'sync_state' => 'synced',
                'sync_error' => null,
                'last_synced_at' => self::SEED_TIMESTAMP,
                'external_updated_at' => self::SEED_TIMESTAMP,
                'extra_attributes' => [
                    'pacing' => 'even',
                    'externally_modified' => false,
                ],
            ],
            [
                'account' => 'WM-ACC-1001',
                'campaign' => 'CMP-ACME-DSS-01',
                'creative' => 'seed-creative-acme-dss-02',
                'external_id' => 'DLI-ACME-02',
                'name' => 'Acme Home Repeat Buyers - Search & Sidebar 728x90',
                'cpm_bid' => '6.2500',
                'budget' => '2400.00',
                'audience_segments' => ['repeat_home_buyers'],
                'placement_slots' => ['search_top_banner', 'browse_sidebar'],
                'status' => 'enabled',
                'sync_state' => 'failed',
                'sync_error' => 'Simulated upstream display pacing validation timeout',
                'last_synced_at' => null,
                'external_updated_at' => '2026-12-05 18:00:00',
                'extra_attributes' => [
                    'pacing' => 'accelerated',
                    'externally_modified' => false,
                ],
            ],
            [
                'account' => 'WM-ACC-1003',
                'campaign' => 'CMP-ACME-DSS-02',
                'creative' => 'seed-creative-acme-dss-03',
                'external_id' => 'DLI-ACME-03',
                'name' => 'Acme Pro 1P Contractors - Holiday Billboard 970x250',
                'cpm_bid' => '9.7500',
                'budget' => '6000.00',
                'audience_segments' => ['diy_pro_contractors', 'power_tool_browsers'],
                'placement_slots' => ['homepage_hero', 'item_page_display'],
                'status' => 'enabled',
                'sync_state' => 'synced',
                'sync_error' => null,
                'last_synced_at' => '2026-12-06 10:18:00',
                'external_updated_at' => '2026-12-06 10:18:00',
                'extra_attributes' => [
                    'pacing' => 'even',
                    'externally_modified' => true,
                    'external_updated_at' => '2026-12-06T10:18:00Z',
                    'last_reconciled_at' => '2026-12-06T10:20:05Z',
                    'external_change_summary' => [
                        'fields' => ['cpm_bid'],
                        'before' => ['cpm_bid' => '8.9000'],
                        'after' => ['cpm_bid' => '9.7500'],
                        'detected_at' => '2026-12-06T10:20:05Z',
                        'source' => 'Walmart Ad Center',
                    ],
                ],
            ],
            [
                'account' => 'WM-ACC-1003',
                'campaign' => 'CMP-ACME-DSS-02',
                'creative' => 'seed-creative-acme-dss-03',
                'external_id' => 'DLI-ACME-04',
                'name' => 'Acme Pro 1P Lapsed Buyers - Category & App',
                'cpm_bid' => '5.4000',
                'budget' => '3000.00',
                'audience_segments' => ['lapsed_tool_buyers_90d'],
                'placement_slots' => ['category_banner', 'app_interstitial'],
                'status' => 'paused',
                'sync_state' => 'synced',
                'sync_error' => null,
                'last_synced_at' => self::SEED_TIMESTAMP,
                'external_updated_at' => self::SEED_TIMESTAMP,
                'extra_attributes' => [
                    'pacing' => 'even',
                    'externally_modified' => false,
                ],
            ],
            [
                'account' => 'NOVA-ACC-2001',
                'campaign' => 'CMP-NOVA-DSS-01',
                'creative' => 'seed-creative-nova-dss-01',
                'external_id' => 'DLI-NOVA-01',
                'name' => 'Nova Oral Care Retargeting - Hero & Search 300x250',
                'cpm_bid' => '7.2000',
                'budget' => '4200.00',
                'audience_segments' => ['oral_care_subscribers', 'personal_care_lookalike'],
                'placement_slots' => ['homepage_hero', 'search_top_banner'],
                'status' => 'enabled',
                'sync_state' => 'synced',
                'sync_error' => null,
                'last_synced_at' => self::SEED_TIMESTAMP,
                'external_updated_at' => self::SEED_TIMESTAMP,
                'extra_attributes' => [
                    'pacing' => 'even',
                    'externally_modified' => false,
                ],
            ],
        ];

        $seeded = [];

        foreach ($definitions as $def) {
            $account = $accounts[$def['account']];
            $campaign = $dssCampaigns[$def['campaign']];
            $creative = $dssCreatives[$def['creative']];

            /** @var DssLineItem $lineItem */
            $lineItem = DssLineItem::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'ad_account_id' => $account->id,
                    'external_id' => $def['external_id'],
                ],
                [
                    'tenant_id' => $account->tenant_id,
                    'campaign_id' => $campaign->id,
                    'creative_id' => $creative->id,
                    'name' => $def['name'],
                    'billing_model' => 'cpm',
                    'cpm_bid' => $def['cpm_bid'],
                    'budget' => $def['budget'],
                    'audience_segments' => $def['audience_segments'],
                    'placement_slots' => $def['placement_slots'],
                    'status' => $def['status'],
                    'sync_state' => $def['sync_state'],
                    'sync_error' => $def['sync_error'],
                    'last_synced_at' => $def['last_synced_at'],
                    'external_updated_at' => $def['external_updated_at'],
                    'extra_attributes' => $def['extra_attributes'],
                    'deleted_at' => null,
                ],
            );

            $seeded[$def['external_id']] = $lineItem;
        }

        return $seeded;
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $dssCampaigns
     * @param  array<string, DssLineItem>  $dssLineItems
     */
    private function seedDssMetricsAndAccountRollups(
        array $accounts,
        array $dssCampaigns,
        array $dssLineItems,
    ): void {
        $startDate = CarbonImmutable::parse(self::START_DATE, 'UTC');
        $endDate = $startDate->addDays(self::DAYS - 1);

        $lineItemsByCampaign = [];
        foreach ($dssLineItems as $lineItem) {
            $lineItemsByCampaign[(int) $lineItem->campaign_id][] = $lineItem;
        }

        $accountsById = [];
        foreach ($accounts as $account) {
            $accountsById[(int) $account->id] = $account;
        }

        $dailyRows = [];

        for ($day = 0; $day < self::DAYS; $day++) {
            $metricDate = $startDate->addDays($day)->format('Y-m-d');

            foreach ($dssCampaigns as $campaign) {
                $account = $accountsById[(int) $campaign->ad_account_id];
                $campaignTotal = $this->emptyMetricBucket();

                foreach ($lineItemsByCampaign[(int) $campaign->id] ?? [] as $lineItem) {
                    $lineMetric = $this->generateDssLineItemMetric($lineItem, $day);

                    $dailyRows[] = $this->buildDailyMetricRow(
                        tenantId: (int) $account->tenant_id,
                        platformId: (int) $account->platform_id,
                        accountId: (int) $account->id,
                        metricDate: $metricDate,
                        entityType: 'dss_line_item',
                        entityId: (int) $lineItem->id,
                        currency: $account->currency,
                        m: $lineMetric,
                    );

                    $this->addBucket($campaignTotal, $lineMetric);
                }

                $dailyRows[] = $this->buildDailyMetricRow(
                    tenantId: (int) $account->tenant_id,
                    platformId: (int) $account->platform_id,
                    accountId: (int) $account->id,
                    metricDate: $metricDate,
                    entityType: 'campaign',
                    entityId: (int) $campaign->id,
                    currency: $account->currency,
                    m: $campaignTotal,
                );
            }
        }

        $this->upsertDailyMetricRows($dailyRows);

        // Strictly idempotent account rollup: recompute from ALL entity_type = 'campaign' rows (SP+SB+SV+DSS).
        $targetAccountIds = array_values(array_map(
            static fn (AdAccount $account): int => (int) $account->id,
            $accounts,
        ));

        $campaignAggregates = DB::table('ad_daily_metrics')
            ->select([
                'tenant_id',
                'platform_id',
                'account_id',
                'metric_date',
                'currency',
            ])
            ->selectRaw('SUM(impressions) AS impressions')
            ->selectRaw('SUM(clicks) AS clicks')
            ->selectRaw('SUM(spend) AS spend')
            ->selectRaw('SUM(advertised_sales_3d) AS advertised_sales_3d')
            ->selectRaw('SUM(other_sales_3d) AS other_sales_3d')
            ->selectRaw('SUM(sales_3d) AS sales_3d')
            ->selectRaw('SUM(orders_3d) AS orders_3d')
            ->selectRaw('SUM(units_3d) AS units_3d')
            ->selectRaw('SUM(advertised_sales_14d) AS advertised_sales_14d')
            ->selectRaw('SUM(other_sales_14d) AS other_sales_14d')
            ->selectRaw('SUM(sales_14d) AS sales_14d')
            ->selectRaw('SUM(orders_14d) AS orders_14d')
            ->selectRaw('SUM(units_14d) AS units_14d')
            ->selectRaw('SUM(advertised_sales_30d) AS advertised_sales_30d')
            ->selectRaw('SUM(other_sales_30d) AS other_sales_30d')
            ->selectRaw('SUM(sales_30d) AS sales_30d')
            ->selectRaw('SUM(orders_30d) AS orders_30d')
            ->selectRaw('SUM(units_30d) AS units_30d')
            ->where('entity_type', 'campaign')
            ->whereIn('account_id', $targetAccountIds)
            ->whereBetween('metric_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->groupBy(['tenant_id', 'platform_id', 'account_id', 'metric_date', 'currency'])
            ->get();

        $accountRows = [];
        foreach ($campaignAggregates as $agg) {
            $accountRows[] = [
                'tenant_id' => (int) $agg->tenant_id,
                'platform_id' => (int) $agg->platform_id,
                'account_id' => (int) $agg->account_id,
                'metric_date' => (string) $agg->metric_date,
                'entity_type' => 'account',
                'entity_id' => (int) $agg->account_id,
                'currency' => (string) $agg->currency,
                'impressions' => (int) $agg->impressions,
                'clicks' => (int) $agg->clicks,
                'spend' => bcadd((string) $agg->spend, '0', 2),
                'advertised_sales_3d' => bcadd((string) $agg->advertised_sales_3d, '0', 2),
                'other_sales_3d' => bcadd((string) $agg->other_sales_3d, '0', 2),
                'sales_3d' => bcadd((string) $agg->sales_3d, '0', 2),
                'orders_3d' => (int) $agg->orders_3d,
                'units_3d' => (int) $agg->units_3d,
                'advertised_sales_14d' => bcadd((string) $agg->advertised_sales_14d, '0', 2),
                'other_sales_14d' => bcadd((string) $agg->other_sales_14d, '0', 2),
                'sales_14d' => bcadd((string) $agg->sales_14d, '0', 2),
                'orders_14d' => (int) $agg->orders_14d,
                'units_14d' => (int) $agg->units_14d,
                'advertised_sales_30d' => bcadd((string) $agg->advertised_sales_30d, '0', 2),
                'other_sales_30d' => bcadd((string) $agg->other_sales_30d, '0', 2),
                'sales_30d' => bcadd((string) $agg->sales_30d, '0', 2),
                'orders_30d' => (int) $agg->orders_30d,
                'units_30d' => (int) $agg->units_30d,
                'created_at' => self::SEED_TIMESTAMP,
                'updated_at' => self::SEED_TIMESTAMP,
            ];
        }

        $this->upsertDailyMetricRows($accountRows);
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $existingCampaigns
     * @return array<string, ApprovalRequest>
     */
    private function seedApprovalRequests(
        Tenant $acme,
        Tenant $nova,
        User $acmeAdmin,
        User $acmeOperator,
        User $novaAdmin,
        array $accounts,
        array $existingCampaigns,
        AutomationRule $pendingRule,
        AutomationRuleRun $pendingRuleRun,
    ): array {
        $acc1001 = $accounts['WM-ACC-1001'];
        $novaAcc2001 = $accounts['NOVA-ACC-2001'];

        $cmp1001 = $existingCampaigns['CMP-ACME-1001'];
        $cmp1002 = $existingCampaigns['CMP-ACME-1002'];
        $cmp1003 = $existingCampaigns['CMP-ACME-1003'];
        $cmpNova2001 = $existingCampaigns['CMP-NOVA-2001'];

        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-approval-acme-pending-budget',
                'requester_id' => (int) $acmeOperator->id,
                'approver_id' => null,
                'trigger_type' => 'sensitive_op',
                'action_type' => 'campaign_inline_budget',
                'target_summary' => sprintf(
                    'Campaign "%s" (#%d): daily_budget $120.00 -> $1250.00',
                    $cmp1001->name,
                    (int) $cmp1001->id,
                ),
                'payload' => [
                    'entity_type' => 'campaign',
                    'entity_id' => (int) $cmp1001->id,
                    'entity_name' => $cmp1001->name,
                    'external_id' => $cmp1001->external_id,
                    'ad_account_id' => (int) $cmp1001->ad_account_id,
                    'changes' => [
                        'daily_budget' => '1250.00',
                    ],
                    'before_snapshot' => [
                        'id' => (int) $cmp1001->id,
                        'name' => $cmp1001->name,
                        'status' => $cmp1001->status,
                        'daily_budget' => '120.00',
                        'total_budget' => '3500.00',
                    ],
                    'after_preview' => [
                        'id' => (int) $cmp1001->id,
                        'name' => $cmp1001->name,
                        'status' => $cmp1001->status,
                        'daily_budget' => '1250.00',
                        'total_budget' => '3500.00',
                    ],
                    'idempotency_key' => 'seed-approval-acme-pending-budget',
                    'options' => [],
                ],
                'risk_reason' => 'Budget risk policy breached: new budget $1250.00 >= threshold $1000.00; increase +$1130.00 >= threshold +$200.00; increase +941.67% >= threshold +50.00%',
                'status' => 'pending',
                'decision_note' => null,
                'decided_at' => null,
                'executed_at' => null,
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-approval-acme-pending-pause',
                'requester_id' => (int) $acmeOperator->id,
                'approver_id' => null,
                'trigger_type' => 'sensitive_op',
                'action_type' => 'campaign_batch_pause',
                'target_summary' => sprintf(
                    'Batch pause 2 campaigns (%s, %s)',
                    $cmp1001->name,
                    $cmp1002->name,
                ),
                'payload' => [
                    'entity_type' => 'campaigns',
                    'ids' => [(int) $cmp1001->id, (int) $cmp1002->id],
                    'ad_account_id' => (int) $acc1001->id,
                    'ad_account_ids' => [(int) $acc1001->id],
                    'action' => 'pause',
                    'value_type' => null,
                    'value' => null,
                    'before_snapshot' => [
                        [
                            'id' => (int) $cmp1001->id,
                            'name' => $cmp1001->name,
                            'status' => 'enabled',
                            'daily_budget' => '120.00',
                        ],
                        [
                            'id' => (int) $cmp1002->id,
                            'name' => $cmp1002->name,
                            'status' => 'enabled',
                            'daily_budget' => '180.00',
                        ],
                    ],
                    'after_preview' => [
                        [
                            'id' => (int) $cmp1001->id,
                            'name' => $cmp1001->name,
                            'status' => 'paused',
                            'daily_budget' => '120.00',
                        ],
                        [
                            'id' => (int) $cmp1002->id,
                            'name' => $cmp1002->name,
                            'status' => 'paused',
                            'daily_budget' => '180.00',
                        ],
                    ],
                    'idempotency_key' => 'seed-approval-acme-pending-pause',
                    'options' => [],
                ],
                'risk_reason' => 'Batch pause targets 2 campaigns (threshold: 2)',
                'status' => 'pending',
                'decision_note' => null,
                'decided_at' => null,
                'executed_at' => null,
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-approval-acme-pending-rule',
                'requester_id' => (int) $acmeOperator->id,
                'approver_id' => null,
                'trigger_type' => 'rule_action',
                'action_type' => 'automation_rule_run',
                'target_summary' => sprintf(
                    'Rule "%s" (%s): %d matched',
                    $pendingRule->name,
                    $pendingRule->entity_type,
                    (int) $pendingRuleRun->matched_count,
                ),
                'payload' => [
                    'rule_id' => (int) $pendingRule->id,
                    'rule_name' => $pendingRule->name,
                    'rule_run_id' => (int) $pendingRuleRun->id,
                    'entity_type' => $pendingRule->entity_type,
                    'matched_count' => (int) $pendingRuleRun->matched_count,
                    'preview_items' => is_array($pendingRuleRun->preview_items)
                        ? array_values($pendingRuleRun->preview_items)
                        : [],
                ],
                'risk_reason' => sprintf(
                    'Automation rule "%s" requires approval before execution (%d matched, %d skipped).',
                    $pendingRule->name,
                    (int) $pendingRuleRun->matched_count,
                    (int) $pendingRuleRun->skipped_count,
                ),
                'status' => 'pending',
                'decision_note' => null,
                'decided_at' => null,
                'executed_at' => null,
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-approval-acme-executed',
                'requester_id' => (int) $acmeOperator->id,
                'approver_id' => (int) $acmeAdmin->id,
                'trigger_type' => 'sensitive_op',
                'action_type' => 'campaign_budget_increase',
                'target_summary' => sprintf(
                    'Campaign "%s" (#%d): daily_budget $80.00 -> $120.00',
                    $cmp1001->name,
                    (int) $cmp1001->id,
                ),
                'payload' => [
                    'entity_type' => 'campaign',
                    'entity_id' => (int) $cmp1001->id,
                    'entity_name' => $cmp1001->name,
                    'external_id' => $cmp1001->external_id,
                    'ad_account_id' => (int) $cmp1001->ad_account_id,
                    'changes' => [
                        'daily_budget' => '120.00',
                    ],
                    'before_snapshot' => [
                        'id' => (int) $cmp1001->id,
                        'name' => $cmp1001->name,
                        'status' => 'enabled',
                        'daily_budget' => '80.00',
                        'total_budget' => '3500.00',
                    ],
                    'after_preview' => [
                        'id' => (int) $cmp1001->id,
                        'name' => $cmp1001->name,
                        'status' => 'enabled',
                        'daily_budget' => '120.00',
                        'total_budget' => '3500.00',
                    ],
                    'execution_result' => [
                        'entity_type' => 'campaign',
                        'entity_id' => (int) $cmp1001->id,
                        'daily_budget' => '120.00',
                        'sync_state' => 'synced',
                        'rate_limited' => false,
                        'sync_failed' => false,
                    ],
                ],
                'risk_reason' => 'Budget risk policy breached: increase +50.00% >= threshold +50.00%',
                'status' => 'executed',
                'decision_note' => 'Approved for weekend Q4 bedding demand ramp.',
                'decided_at' => '2026-12-04 14:10:00',
                'executed_at' => '2026-12-04 14:10:02',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-approval-acme-rejected',
                'requester_id' => (int) $acmeOperator->id,
                'approver_id' => (int) $acmeAdmin->id,
                'trigger_type' => 'sensitive_op',
                'action_type' => 'campaign_batch_pause',
                'target_summary' => sprintf(
                    'Batch pause 2 campaigns (%s, %s)',
                    $cmp1001->name,
                    $cmp1003->name,
                ),
                'payload' => [
                    'entity_type' => 'campaigns',
                    'ids' => [(int) $cmp1001->id, (int) $cmp1003->id],
                    'ad_account_id' => (int) $acc1001->id,
                    'ad_account_ids' => [(int) $acc1001->id],
                    'action' => 'pause',
                    'value_type' => null,
                    'value' => null,
                    'before_snapshot' => [
                        [
                            'id' => (int) $cmp1001->id,
                            'name' => $cmp1001->name,
                            'status' => 'enabled',
                            'daily_budget' => '120.00',
                        ],
                        [
                            'id' => (int) $cmp1003->id,
                            'name' => $cmp1003->name,
                            'status' => 'enabled',
                            'daily_budget' => '90.00',
                        ],
                    ],
                    'after_preview' => [
                        [
                            'id' => (int) $cmp1001->id,
                            'name' => $cmp1001->name,
                            'status' => 'paused',
                            'daily_budget' => '120.00',
                        ],
                        [
                            'id' => (int) $cmp1003->id,
                            'name' => $cmp1003->name,
                            'status' => 'paused',
                            'daily_budget' => '90.00',
                        ],
                    ],
                ],
                'risk_reason' => 'Batch pause targets 2 campaigns (threshold: 2)',
                'status' => 'rejected',
                'decision_note' => 'Keep core SP Auto and SB Showcase active during Cyber Week halo window.',
                'decided_at' => '2026-12-05 09:30:00',
                'executed_at' => null,
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-approval-nova-pending',
                'requester_id' => (int) $novaAdmin->id,
                'approver_id' => null,
                'trigger_type' => 'sensitive_op',
                'action_type' => 'campaign_budget_increase',
                'target_summary' => sprintf(
                    'Campaign "%s" (#%d): daily_budget $160.00 -> $1600.00',
                    $cmpNova2001->name,
                    (int) $cmpNova2001->id,
                ),
                'payload' => [
                    'entity_type' => 'campaign',
                    'entity_id' => (int) $cmpNova2001->id,
                    'entity_name' => $cmpNova2001->name,
                    'external_id' => $cmpNova2001->external_id,
                    'ad_account_id' => (int) $novaAcc2001->id,
                    'changes' => [
                        'daily_budget' => '1600.00',
                    ],
                    'before_snapshot' => [
                        'id' => (int) $cmpNova2001->id,
                        'name' => $cmpNova2001->name,
                        'status' => $cmpNova2001->status,
                        'daily_budget' => '160.00',
                        'total_budget' => '4500.00',
                    ],
                    'after_preview' => [
                        'id' => (int) $cmpNova2001->id,
                        'name' => $cmpNova2001->name,
                        'status' => $cmpNova2001->status,
                        'daily_budget' => '1600.00',
                        'total_budget' => '4500.00',
                    ],
                    'idempotency_key' => 'seed-approval-nova-pending',
                    'options' => [],
                ],
                'risk_reason' => 'Budget risk policy breached: new budget $1600.00 >= threshold $1500.00; increase +$1440.00 >= threshold +$300.00; increase +900.00% >= threshold +50.00%',
                'status' => 'pending',
                'decision_note' => null,
                'decided_at' => null,
                'executed_at' => null,
            ],
        ];

        $seeded = [];

        foreach ($definitions as $def) {
            /** @var ApprovalRequest $approval */
            $approval = ApprovalRequest::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'requester_id' => $def['requester_id'],
                    'approver_id' => $def['approver_id'],
                    'trigger_type' => $def['trigger_type'],
                    'action_type' => $def['action_type'],
                    'target_summary' => $def['target_summary'],
                    'payload' => $def['payload'],
                    'risk_reason' => $def['risk_reason'],
                    'status' => $def['status'],
                    'decision_note' => $def['decision_note'],
                    'decided_at' => $def['decided_at'],
                    'executed_at' => $def['executed_at'],
                ],
            );

            $seeded[$def['seed_key']] = $approval;
        }

        return $seeded;
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $existingCampaigns
     * @param  array<string, AdCampaign>  $dssCampaigns
     * @param  array<string, DssLineItem>  $dssLineItems
     */
    private function seedReconciliationLogs(
        Tenant $acme,
        Tenant $nova,
        array $accounts,
        array $existingCampaigns,
        array $dssCampaigns,
        array $dssLineItems,
    ): void {
        $cmp1001 = $existingCampaigns['CMP-ACME-1001'];
        $cmp1002 = $existingCampaigns['CMP-ACME-1002'];
        $cmpDss02 = $dssCampaigns['CMP-ACME-DSS-02'];
        $dliAcme03 = $dssLineItems['DLI-ACME-03'];
        $cmpNova2001 = $existingCampaigns['CMP-NOVA-2001'];

        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-recon-acme-1001-inc',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'sync_mode' => 'incremental',
                'external_changes_count' => 2,
                'overwritten_count' => 2,
                'conflicts' => [
                    [
                        'entity_type' => 'campaign',
                        'entity_id' => (int) $cmp1002->id,
                        'external_id' => $cmp1002->external_id,
                        'entity_name' => $cmp1002->name,
                        'field' => 'daily_budget',
                        'local_value' => '160.00',
                        'external_value' => '180.00',
                        'local_updated_at' => '2026-12-05T12:00:00Z',
                        'external_updated_at' => '2026-12-05T16:15:00Z',
                        'resolution' => 'external_overwrote_local',
                    ],
                    [
                        'entity_type' => 'campaign',
                        'entity_id' => (int) $cmp1001->id,
                        'external_id' => $cmp1001->external_id,
                        'entity_name' => $cmp1001->name,
                        'field' => 'total_budget',
                        'local_value' => '3200.00',
                        'external_value' => '3500.00',
                        'local_updated_at' => '2026-12-05T12:00:00Z',
                        'external_updated_at' => '2026-12-05T16:18:00Z',
                        'resolution' => 'external_overwrote_local',
                    ],
                ],
                'status' => 'completed',
                'error_message' => null,
                'started_at' => '2026-12-05 16:20:00',
                'finished_at' => '2026-12-05 16:20:04',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-recon-acme-1003-full',
                'ad_account_id' => (int) $accounts['WM-ACC-1003']->id,
                'sync_mode' => 'full',
                'external_changes_count' => 2,
                'overwritten_count' => 2,
                'conflicts' => [
                    [
                        'entity_type' => 'campaign',
                        'entity_id' => (int) $cmpDss02->id,
                        'external_id' => $cmpDss02->external_id,
                        'entity_name' => $cmpDss02->name,
                        'field' => 'daily_budget',
                        'local_value' => '300.00',
                        'external_value' => '350.00',
                        'local_updated_at' => '2026-12-06T08:00:00Z',
                        'external_updated_at' => '2026-12-06T10:15:00Z',
                        'resolution' => 'external_overwrote_local',
                    ],
                    [
                        'entity_type' => 'dss_line_item',
                        'entity_id' => (int) $dliAcme03->id,
                        'external_id' => $dliAcme03->external_id,
                        'entity_name' => $dliAcme03->name,
                        'field' => 'cpm_bid',
                        'local_value' => '8.9000',
                        'external_value' => '9.7500',
                        'local_updated_at' => '2026-12-06T08:05:00Z',
                        'external_updated_at' => '2026-12-06T10:18:00Z',
                        'resolution' => 'external_overwrote_local',
                    ],
                ],
                'status' => 'completed',
                'error_message' => null,
                'started_at' => '2026-12-06 10:20:00',
                'finished_at' => '2026-12-06 10:20:05',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-recon-nova-2001-inc',
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'sync_mode' => 'incremental',
                'external_changes_count' => 1,
                'overwritten_count' => 1,
                'conflicts' => [
                    [
                        'entity_type' => 'campaign',
                        'entity_id' => (int) $cmpNova2001->id,
                        'external_id' => $cmpNova2001->external_id,
                        'entity_name' => $cmpNova2001->name,
                        'field' => 'daily_budget',
                        'local_value' => '150.00',
                        'external_value' => '160.00',
                        'local_updated_at' => '2026-12-05T15:00:00Z',
                        'external_updated_at' => '2026-12-05T18:05:00Z',
                        'resolution' => 'external_overwrote_local',
                    ],
                ],
                'status' => 'completed',
                'error_message' => null,
                'started_at' => '2026-12-05 18:10:00',
                'finished_at' => '2026-12-05 18:10:03',
            ],
        ];

        $seededLogs = [];

        foreach ($definitions as $def) {
            /** @var ReconciliationLog $log */
            $log = ReconciliationLog::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'ad_account_id' => $def['ad_account_id'],
                    'sync_mode' => $def['sync_mode'],
                    'external_changes_count' => $def['external_changes_count'],
                    'overwritten_count' => $def['overwritten_count'],
                    'conflicts' => $def['conflicts'],
                    'status' => $def['status'],
                    'error_message' => $def['error_message'],
                    'started_at' => $def['started_at'],
                    'finished_at' => $def['finished_at'],
                ],
            );

            $seededLogs[$def['seed_key']] = $log;
        }

        // Mark CMP-ACME-1002 as externally modified while preserving existing multipliers & dayparting flags.
        $cmp1002Extra = is_array($cmp1002->extra_attributes) ? $cmp1002->extra_attributes : [];
        $cmp1002Extra['externally_modified'] = true;
        $cmp1002Extra['external_updated_at'] = '2026-12-05T16:15:00Z';
        $cmp1002Extra['last_reconciled_at'] = '2026-12-05T16:20:04Z';
        $cmp1002Extra['last_reconciliation_log_id'] = (int) $seededLogs['seed-recon-acme-1001-inc']->id;
        $cmp1002Extra['external_change_summary'] = [
            'fields' => ['daily_budget'],
            'before' => ['daily_budget' => '160.00'],
            'after' => ['daily_budget' => '180.00'],
            'detected_at' => '2026-12-05T16:20:04Z',
            'source' => 'Walmart Ad Center',
        ];

        $cmp1002->forceFill([
            'external_updated_at' => '2026-12-05 16:15:00',
            'extra_attributes' => $cmp1002Extra,
        ])->save();

        // Also link last_reconciliation_log_id onto CMP-ACME-DSS-02 & DLI-ACME-03.
        $recon1003Id = (int) $seededLogs['seed-recon-acme-1003-full']->id;

        $dss02Extra = is_array($cmpDss02->extra_attributes) ? $cmpDss02->extra_attributes : [];
        $dss02Extra['last_reconciliation_log_id'] = $recon1003Id;
        $cmpDss02->forceFill(['extra_attributes' => $dss02Extra])->save();

        $dli03Extra = is_array($dliAcme03->extra_attributes) ? $dliAcme03->extra_attributes : [];
        $dli03Extra['last_reconciliation_log_id'] = $recon1003Id;
        $dliAcme03->forceFill(['extra_attributes' => $dli03Extra])->save();
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $existingCampaigns
     * @param  array<string, DssLineItem>  $dssLineItems
     */
    private function seedExternalSyncAnnotations(
        array $accounts,
        array $existingCampaigns,
        array $dssLineItems,
    ): void {
        $definitions = [
            [
                'key' => 'seed-anno-p5-01',
                'account' => 'WM-ACC-1001',
                'entity_type' => 'campaign',
                'entity_id' => (int) $existingCampaigns['CMP-ACME-1002']->id,
                'date' => '2026-12-05',
                'event_at' => '2026-12-05 16:20:04',
                'title' => sprintf('Walmart Ad Center updated campaign "%s"', $existingCampaigns['CMP-ACME-1002']->name),
                'actor' => 'Walmart Ad Center Sync',
                'detail' => [
                    'before' => ['daily_budget' => '160.00'],
                    'after' => ['daily_budget' => '180.00'],
                ],
            ],
            [
                'key' => 'seed-anno-p5-02',
                'account' => 'WM-ACC-1003',
                'entity_type' => 'dss_line_item',
                'entity_id' => (int) $dssLineItems['DLI-ACME-03']->id,
                'date' => '2026-12-06',
                'event_at' => '2026-12-06 10:20:05',
                'title' => sprintf('Walmart Ad Center updated dss_line_item "%s"', $dssLineItems['DLI-ACME-03']->name),
                'actor' => 'Walmart Ad Center Sync',
                'detail' => [
                    'before' => ['cpm_bid' => '8.9000'],
                    'after' => ['cpm_bid' => '9.7500'],
                ],
            ],
            [
                'key' => 'seed-anno-p5-03',
                'account' => 'NOVA-ACC-2001',
                'entity_type' => 'campaign',
                'entity_id' => (int) $existingCampaigns['CMP-NOVA-2001']->id,
                'date' => '2026-12-05',
                'event_at' => '2026-12-05 18:10:03',
                'title' => sprintf('Walmart Ad Center updated campaign "%s"', $existingCampaigns['CMP-NOVA-2001']->name),
                'actor' => 'Walmart Ad Center Sync',
                'detail' => [
                    'before' => ['daily_budget' => '150.00'],
                    'after' => ['daily_budget' => '160.00'],
                ],
            ],
        ];

        $rows = [];
        foreach ($definitions as $def) {
            $account = $accounts[$def['account']];
            $rows[] = [
                'tenant_id' => (int) $account->tenant_id,
                'account_id' => (int) $account->id,
                'entity_type' => $def['entity_type'],
                'entity_id' => $def['entity_id'],
                'event_date' => $def['date'],
                'event_at' => $def['event_at'],
                'event_type' => 'external_sync',
                'title' => $def['title'],
                'detail' => json_encode($def['detail'], JSON_THROW_ON_ERROR),
                'actor_name' => $def['actor'],
                'seed_key' => $def['key'],
                'created_at' => self::SEED_TIMESTAMP,
                'updated_at' => self::SEED_TIMESTAMP,
            ];
        }

        DB::table('ad_event_annotations')->upsert(
            $rows,
            ['tenant_id', 'seed_key'],
            ['account_id', 'entity_type', 'entity_id', 'event_date', 'event_at', 'event_type', 'title', 'detail', 'actor_name', 'updated_at'],
        );
    }

    private function seedFineGrainedDataScope(
        Tenant $acme,
        Department $us1pTeam,
        AdAccount $acc1003,
        AdCampaign $cmp1006,
        AdCampaign $cmpDss02,
    ): void {
        DataPermissionScope::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            [
                'tenant_id' => $acme->id,
                'subject_type' => 'department',
                'subject_id' => (int) $us1pTeam->id,
            ],
            [
                'scope_mode' => 'custom',
                'platform_ids' => null,
                'store_ids' => null,
                'ad_account_ids' => [(int) $acc1003->id],
                'sku_list' => ['ACME-PRO-001', 'ACME-PRO-002'],
                'campaign_ids' => [(int) $cmp1006->id, (int) $cmpDss02->id],
            ],
        );
    }

    private function seedAuditLogs(
        Tenant $acme,
        User $acmeOperator,
        AdCampaign $cmp1001,
        AdCampaign $cmpDss02,
        ApprovalRequest $pendingBudgetApproval,
    ): void {
        $entries = [
            [
                'tenant_id' => $acme->id,
                'trace_id' => 'seed-audit-p5-pending-001',
                'actor_type' => 'human',
                'user_id' => (int) $acmeOperator->id,
                'actor_name' => $acmeOperator->name,
                'module' => 'approvals',
                'action' => 'campaign_inline_budget',
                'auditable_type' => AdCampaign::class,
                'auditable_id' => (int) $cmp1001->id,
                'before_snapshot' => [
                    'id' => (int) $cmp1001->id,
                    'name' => $cmp1001->name,
                    'daily_budget' => '120.00',
                ],
                'after_snapshot' => [
                    'approval_request_id' => (int) $pendingBudgetApproval->id,
                    'changes' => ['daily_budget' => '1250.00'],
                    'risk_reason' => $pendingBudgetApproval->risk_reason,
                ],
                'diff' => [
                    'daily_budget' => ['before' => '120.00', 'after' => '1250.00'],
                ],
                'execution_status' => 'pending_approval',
                'api_latency_ms' => 14,
                'error_message' => null,
                'ip_address' => '10.0.1.24',
                'created_at' => '2026-12-06 09:45:00',
            ],
            [
                'tenant_id' => $acme->id,
                'trace_id' => 'seed-audit-p5-recon-001',
                'actor_type' => 'external_sync',
                'user_id' => null,
                'actor_name' => 'External Ad Platform Sync',
                'module' => 'reconciliation',
                'action' => 'reconcile_campaign_overwrite',
                'auditable_type' => AdCampaign::class,
                'auditable_id' => (int) $cmpDss02->id,
                'before_snapshot' => [
                    'id' => (int) $cmpDss02->id,
                    'name' => $cmpDss02->name,
                    'daily_budget' => '300.00',
                ],
                'after_snapshot' => [
                    'id' => (int) $cmpDss02->id,
                    'name' => $cmpDss02->name,
                    'daily_budget' => '350.00',
                ],
                'diff' => [
                    'daily_budget' => ['before' => '300.00', 'after' => '350.00'],
                ],
                'execution_status' => 'success',
                'api_latency_ms' => 86,
                'error_message' => null,
                'ip_address' => null,
                'created_at' => '2026-12-06 10:20:05',
            ],
        ];

        foreach ($entries as $entry) {
            AuditLog::withoutGlobalScope(AuditLogScope::class)->updateOrCreate(
                [
                    'tenant_id' => $entry['tenant_id'],
                    'trace_id' => $entry['trace_id'],
                ],
                [
                    'actor_type' => $entry['actor_type'],
                    'user_id' => $entry['user_id'],
                    'actor_name' => $entry['actor_name'],
                    'module' => $entry['module'],
                    'action' => $entry['action'],
                    'auditable_type' => $entry['auditable_type'],
                    'auditable_id' => $entry['auditable_id'],
                    'before_snapshot' => $entry['before_snapshot'],
                    'after_snapshot' => $entry['after_snapshot'],
                    'diff' => $entry['diff'],
                    'execution_status' => $entry['execution_status'],
                    'api_latency_ms' => $entry['api_latency_ms'],
                    'error_message' => $entry['error_message'],
                    'ip_address' => $entry['ip_address'],
                    'created_at' => $entry['created_at'],
                ],
            );
        }
    }

    /**
     * @return array<string, int>
     */
    private function generateDssLineItemMetric(DssLineItem $lineItem, int $day): array
    {
        $h = $this->deterministicHashInt("dss|{$lineItem->external_id}|{$day}");
        $bfcmBump = ($day >= 76 && $day <= 85) ? 550 : 0;

        if ($lineItem->status === 'paused') {
            $impressions = 4450 + ($day * 8) + ($h % 950);
            $cpmCents = 555 + (($h >> 5) % 65); // $5.55 .. $6.19
            $roasBp = 140 + (($h >> 12) % 35); // 1.40x .. 1.74x
        } else {
            $baseByExternalId = match ($lineItem->external_id) {
                'DLI-ACME-01' => 4800,
                'DLI-ACME-02' => 5400,
                'DLI-ACME-03' => 4700,
                default => 5100,
            };
            $impressions = $baseByExternalId + ($day * 22) + ($h % 1650) + $bfcmBump;

            $cpmRange = match ($lineItem->external_id) {
                'DLI-ACME-01' => [760, 110], // $7.60 .. $8.69
                'DLI-ACME-02' => [565, 95],  // $5.65 .. $6.59
                'DLI-ACME-03' => [815, 115], // $8.15 .. $9.29
                default => [665, 105],       // $6.65 .. $7.69
            };
            $cpmCents = $cpmRange[0] + (($h >> 5) % $cpmRange[1]);
            $roasBp = 155 + (($h >> 12) % 50); // 1.55x .. 2.04x
        }

        $spendCents = max(2500, intdiv($impressions * $cpmCents + 500, 1000));
        $ctrBp = 35 + (($h >> 9) % 42); // 0.35% .. 0.76%
        $clicks = max(12, min($impressions, intdiv($impressions * $ctrBp, 10000)));

        $sales14dCents = max($spendCents, intdiv($spendCents * $roasBp, 100));
        $advShare14d = 64 + (($h >> 16) % 16); // 64% .. 79%
        $adv14dCents = intdiv($sales14dCents * $advShare14d, 100);
        $other14dCents = $sales14dCents - $adv14dCents;

        $adv3dCents = intdiv($adv14dCents * (70 + (($h >> 20) % 14)), 100);
        $other3dCents = intdiv($other14dCents * (66 + (($h >> 22) % 14)), 100);

        $adv30dCents = $adv14dCents + intdiv($adv14dCents * (8 + (($h >> 24) % 10)), 100);
        $other30dCents = $other14dCents + intdiv($other14dCents * (10 + (($h >> 26) % 12)), 100);

        $orders14d = max(1, intdiv($clicks * (5 + (($h >> 14) % 5)), 100));
        $orders3d = max(0, min($orders14d, intdiv($orders14d * 70, 100)));
        $orders30d = $orders14d + (($h % 4) === 0 ? 1 : 0);

        $units3d = $orders3d;
        $units14d = max($units3d, $orders14d + (($h >> 4) % 2));
        $units30d = max($units14d, $orders30d + (($h >> 6) % 2));

        return [
            'impressions' => $impressions,
            'clicks' => $clicks,
            'spend' => $spendCents,
            'adv_sales_3d' => $adv3dCents,
            'other_sales_3d' => $other3dCents,
            'orders_3d' => $orders3d,
            'units_3d' => $units3d,
            'adv_sales_14d' => $adv14dCents,
            'other_sales_14d' => $other14dCents,
            'orders_14d' => $orders14d,
            'units_14d' => $units14d,
            'adv_sales_30d' => $adv30dCents,
            'other_sales_30d' => $other30dCents,
            'orders_30d' => $orders30d,
            'units_30d' => $units30d,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function upsertDailyMetricRows(array $rows): void
    {
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('ad_daily_metrics')->upsert(
                $chunk,
                ['account_id', 'metric_date', 'entity_type', 'entity_id'],
                [
                    'tenant_id',
                    'platform_id',
                    'currency',
                    'impressions',
                    'clicks',
                    'spend',
                    'advertised_sales_3d',
                    'other_sales_3d',
                    'sales_3d',
                    'orders_3d',
                    'units_3d',
                    'advertised_sales_14d',
                    'other_sales_14d',
                    'sales_14d',
                    'orders_14d',
                    'units_14d',
                    'advertised_sales_30d',
                    'other_sales_30d',
                    'sales_30d',
                    'orders_30d',
                    'units_30d',
                    'updated_at',
                ],
            );
        }
    }

    /**
     * @return array<string, int>
     */
    private function emptyMetricBucket(): array
    {
        return [
            'impressions' => 0,
            'clicks' => 0,
            'spend' => 0,
            'adv_sales_3d' => 0,
            'other_sales_3d' => 0,
            'orders_3d' => 0,
            'units_3d' => 0,
            'adv_sales_14d' => 0,
            'other_sales_14d' => 0,
            'orders_14d' => 0,
            'units_14d' => 0,
            'adv_sales_30d' => 0,
            'other_sales_30d' => 0,
            'orders_30d' => 0,
            'units_30d' => 0,
        ];
    }

    /**
     * @param  array<string, int>  $target
     * @param  array<string, int>  $delta
     */
    private function addBucket(array &$target, array $delta): void
    {
        foreach ($target as $key => $val) {
            $target[$key] = $val + $delta[$key];
        }
    }

    /**
     * @param  array<string, int>  $m
     * @return array<string, mixed>
     */
    private function buildDailyMetricRow(
        int $tenantId,
        int $platformId,
        int $accountId,
        string $metricDate,
        string $entityType,
        int $entityId,
        string $currency,
        array $m,
    ): array {
        $sales3d = $m['adv_sales_3d'] + $m['other_sales_3d'];
        $sales14d = $m['adv_sales_14d'] + $m['other_sales_14d'];
        $sales30d = $m['adv_sales_30d'] + $m['other_sales_30d'];

        return [
            'tenant_id' => $tenantId,
            'platform_id' => $platformId,
            'account_id' => $accountId,
            'metric_date' => $metricDate,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'currency' => $currency,
            'impressions' => $m['impressions'],
            'clicks' => $m['clicks'],
            'spend' => $this->formatCents($m['spend']),
            'advertised_sales_3d' => $this->formatCents($m['adv_sales_3d']),
            'other_sales_3d' => $this->formatCents($m['other_sales_3d']),
            'sales_3d' => $this->formatCents($sales3d),
            'orders_3d' => $m['orders_3d'],
            'units_3d' => $m['units_3d'],
            'advertised_sales_14d' => $this->formatCents($m['adv_sales_14d']),
            'other_sales_14d' => $this->formatCents($m['other_sales_14d']),
            'sales_14d' => $this->formatCents($sales14d),
            'orders_14d' => $m['orders_14d'],
            'units_14d' => $m['units_14d'],
            'advertised_sales_30d' => $this->formatCents($m['adv_sales_30d']),
            'other_sales_30d' => $this->formatCents($m['other_sales_30d']),
            'sales_30d' => $this->formatCents($sales30d),
            'orders_30d' => $m['orders_30d'],
            'units_30d' => $m['units_30d'],
            'created_at' => self::SEED_TIMESTAMP,
            'updated_at' => self::SEED_TIMESTAMP,
        ];
    }

    private function deterministicHashInt(string $seed): int
    {
        return (int) sprintf('%u', crc32($seed));
    }

    private function formatCents(int $cents): string
    {
        $safe = max(0, $cents);

        return sprintf('%d.%02d', intdiv($safe, 100), $safe % 100);
    }
}
