<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Ads\CreativeReviewService;
use App\Domain\Automation\DaypartingService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdSearchTermMetric;
use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\DaypartingSchedule;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

class Phase4AutomationSeeder extends Seeder
{
    private const string SEED_TIMESTAMP = '2026-12-06 18:00:00';

    public function run(): void
    {
        $tenantContext = app(TenantContext::class);
        $dataScopeResolver = app(DataScopeResolver::class);
        $daypartingService = app(DaypartingService::class);
        $creativeReviewService = app(CreativeReviewService::class);

        $tenantContext->runWithoutTenantScope(function () use ($dataScopeResolver, $daypartingService, $creativeReviewService): void {
            $dataScopeResolver->withoutAdDataScope(function () use ($daypartingService, $creativeReviewService): void {
                $this->seedAll($daypartingService, $creativeReviewService);
            });
        });
    }

    private function seedAll(
        DaypartingService $daypartingService,
        CreativeReviewService $creativeReviewService,
    ): void {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();

        $accounts = [
            'WM-ACC-1001' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1001')->firstOrFail(),
            'WM-ACC-1003' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1003')->firstOrFail(),
            'NOVA-ACC-2001' => AdAccount::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'NOVA-ACC-2001')->firstOrFail(),
        ];

        $campaigns = [
            'CMP-ACME-1001' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1001')->firstOrFail(),
            'CMP-ACME-1002' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1002')->firstOrFail(),
            'CMP-ACME-1003' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1003')->firstOrFail(),
            'CMP-ACME-1006' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1006')->firstOrFail(),
            'CMP-ACME-1007' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1007')->firstOrFail(),
            'CMP-NOVA-2001' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'CMP-NOVA-2001')->firstOrFail(),
            'CMP-NOVA-2002' => AdCampaign::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'CMP-NOVA-2002')->firstOrFail(),
        ];

        $keywords = [
            'KW-ACME-01' => AdKeyword::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'KW-ACME-01')->firstOrFail(),
            'KW-ACME-02' => AdKeyword::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'KW-ACME-02')->firstOrFail(),
            'KW-NOVA-24' => AdKeyword::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'KW-NOVA-24')->firstOrFail(),
        ];

        $itemAcme13 = AdItem::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'ITEM-ACME-13')->firstOrFail();

        $searchTermAcme = AdSearchTermMetric::withoutGlobalScopes()
            ->where('tenant_id', $acme->id)
            ->where('account_id', $accounts['WM-ACC-1001']->id)
            ->orderBy('id')
            ->first();

        $rules = $this->seedAutomationRules($acme, $nova, $accounts);
        $this->seedAutomationRuleRuns($acme, $nova, $acmeAdmin, $acmeOperator, $novaAdmin, $accounts, $campaigns, $keywords, $itemAcme13, $searchTermAcme, $rules);
        $this->seedDaypartingSchedules($acme, $nova, $accounts, $campaigns, $daypartingService);
        $alertRules = $this->seedAlertRules($acme, $nova, $accounts);
        $this->seedAlertLogs($acme, $nova, $accounts, $campaigns, $alertRules);
        $this->seedAdCreatives($acme, $nova, $accounts, $campaigns, $creativeReviewService);
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @return array<string, AutomationRule>
     */
    private function seedAutomationRules(Tenant $acme, Tenant $nova, array $accounts): array
    {
        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-rule-acme-kw-acos',
                'name' => 'US Home 3P High-ACOS Keyword Bid Trim',
                'description' => 'Reduce bid by 15% when 14d ACOS exceeds 30% with at least 10 clicks (requires operator/supervisor approval).',
                'entity_type' => 'keyword',
                'scope_filter' => ['ad_account_ids' => [(int) $accounts['WM-ACC-1001']->id]],
                'conditions' => [
                    'logic' => 'and',
                    'lookback_days' => 14,
                    'attribution_window' => '14d',
                    'items' => [
                        ['metric' => 'acos', 'operator' => 'gt', 'value' => 30],
                        ['metric' => 'clicks', 'operator' => 'gte', 'value' => 10],
                    ],
                ],
                'actions' => [
                    ['type' => 'adjust_bid_pct', 'value' => -15, 'min_value' => '0.3000'],
                ],
                'execution_mode' => 'approval',
                'schedule_cron' => '0 */4 * * *',
                'cooldown_hours' => 24,
                'is_enabled' => true,
                'last_run_at' => self::SEED_TIMESTAMP,
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-rule-acme-cmp-roas',
                'name' => 'US Home 3P Winner Campaign Budget Boost',
                'description' => 'Automatically scale daily budget by +10% when 14d ROAS >= 3.5 and spend >= $100.',
                'entity_type' => 'campaign',
                'scope_filter' => ['ad_account_ids' => [(int) $accounts['WM-ACC-1001']->id]],
                'conditions' => [
                    'logic' => 'and',
                    'lookback_days' => 14,
                    'attribution_window' => '14d',
                    'items' => [
                        ['metric' => 'roas', 'operator' => 'gte', 'value' => 3.5],
                        ['metric' => 'spend', 'operator' => 'gte', 'value' => 100],
                    ],
                ],
                'actions' => [
                    ['type' => 'adjust_budget_pct', 'value' => 10, 'max_value' => '500.00'],
                ],
                'execution_mode' => 'auto',
                'schedule_cron' => '0 6 * * *',
                'cooldown_hours' => 48,
                'is_enabled' => true,
                'last_run_at' => '2026-12-06 06:00:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-rule-acme-st-negate',
                'name' => 'US Home 3P Zero-Order Search Term Negation (Dry-run)',
                'description' => 'Identify bleeding search terms with >= 20 clicks and 0 orders for negative exact exclusion.',
                'entity_type' => 'search_term',
                'scope_filter' => ['ad_account_ids' => [(int) $accounts['WM-ACC-1001']->id]],
                'conditions' => [
                    'logic' => 'and',
                    'lookback_days' => 14,
                    'attribution_window' => '14d',
                    'items' => [
                        ['metric' => 'clicks', 'operator' => 'gte', 'value' => 20],
                        ['metric' => 'orders', 'operator' => 'eq', 'value' => 0],
                    ],
                ],
                'actions' => [
                    ['type' => 'add_negative_keyword', 'match_type' => 'negative_exact', 'level' => 'ad_group'],
                ],
                'execution_mode' => 'dry_run',
                'schedule_cron' => '0 8 * * *',
                'cooldown_hours' => 72,
                'is_enabled' => true,
                'last_run_at' => '2026-12-06 08:00:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-rule-acme-item-1p',
                'name' => 'US Pro 1P High-ACOS Item Pause Guard',
                'description' => 'Queue promoted items under 1P Supplier account with ACOS > 35% for pause approval.',
                'entity_type' => 'item',
                'scope_filter' => ['ad_account_ids' => [(int) $accounts['WM-ACC-1003']->id]],
                'conditions' => [
                    'logic' => 'and',
                    'lookback_days' => 14,
                    'attribution_window' => '14d',
                    'items' => [
                        ['metric' => 'acos', 'operator' => 'gt', 'value' => 35],
                    ],
                ],
                'actions' => [
                    ['type' => 'pause'],
                ],
                'execution_mode' => 'approval',
                'schedule_cron' => '0 */6 * * *',
                'cooldown_hours' => 24,
                'is_enabled' => true,
                'last_run_at' => '2026-12-06 12:00:00',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-rule-nova-kw-bid',
                'name' => 'Nova US Oral Care Top-ROAS Bid Boost',
                'description' => 'Preview +12% bid increase on keywords with 14d ROAS >= 3.0.',
                'entity_type' => 'keyword',
                'scope_filter' => ['ad_account_ids' => [(int) $accounts['NOVA-ACC-2001']->id]],
                'conditions' => [
                    'logic' => 'and',
                    'lookback_days' => 14,
                    'attribution_window' => '14d',
                    'items' => [
                        ['metric' => 'roas', 'operator' => 'gte', 'value' => 3.0],
                    ],
                ],
                'actions' => [
                    ['type' => 'adjust_bid_pct', 'value' => 12],
                ],
                'execution_mode' => 'dry_run',
                'schedule_cron' => '0 */4 * * *',
                'cooldown_hours' => 24,
                'is_enabled' => true,
                'last_run_at' => '2026-12-06 16:00:00',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-rule-nova-cmp-pause',
                'name' => 'Nova US Campaign ACOS Stop-Loss',
                'description' => 'Require approval before pausing campaigns exceeding 45% ACOS.',
                'entity_type' => 'campaign',
                'scope_filter' => ['ad_account_ids' => [(int) $accounts['NOVA-ACC-2001']->id]],
                'conditions' => [
                    'logic' => 'and',
                    'lookback_days' => 14,
                    'attribution_window' => '14d',
                    'items' => [
                        ['metric' => 'acos', 'operator' => 'gt', 'value' => 45],
                    ],
                ],
                'actions' => [
                    ['type' => 'pause'],
                ],
                'execution_mode' => 'approval',
                'schedule_cron' => '0 2 * * *',
                'cooldown_hours' => 48,
                'is_enabled' => true,
                'last_run_at' => null,
            ],
        ];

        $seeded = [];

        foreach ($definitions as $def) {
            /** @var AutomationRule $rule */
            $rule = AutomationRule::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'name' => $def['name'],
                    'description' => $def['description'],
                    'entity_type' => $def['entity_type'],
                    'scope_filter' => $def['scope_filter'],
                    'conditions' => $def['conditions'],
                    'actions' => $def['actions'],
                    'execution_mode' => $def['execution_mode'],
                    'schedule_cron' => $def['schedule_cron'],
                    'cooldown_hours' => $def['cooldown_hours'],
                    'is_enabled' => $def['is_enabled'],
                    'last_run_at' => $def['last_run_at'],
                    'deleted_at' => null,
                ],
            );

            $seeded[$def['seed_key']] = $rule;
        }

        return $seeded;
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $campaigns
     * @param  array<string, AdKeyword>  $keywords
     * @param  array<string, AutomationRule>  $rules
     */
    private function seedAutomationRuleRuns(
        Tenant $acme,
        Tenant $nova,
        User $acmeAdmin,
        User $acmeOperator,
        User $novaAdmin,
        array $accounts,
        array $campaigns,
        array $keywords,
        AdItem $itemAcme13,
        ?AdSearchTermMetric $searchTermAcme,
        array $rules,
    ): void {
        $acc1001 = $accounts['WM-ACC-1001'];
        $acc1003 = $accounts['WM-ACC-1003'];
        $novaAcc2001 = $accounts['NOVA-ACC-2001'];

        $cmp1001 = $campaigns['CMP-ACME-1001'];
        $cmp1002 = $campaigns['CMP-ACME-1002'];
        $cmp1006 = $campaigns['CMP-ACME-1006'];
        $cmpNova2001 = $campaigns['CMP-NOVA-2001'];

        $kw01 = $keywords['KW-ACME-01'];
        $kw02 = $keywords['KW-ACME-02'];
        $kwNova24 = $keywords['KW-NOVA-24'];

        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-run-acme-completed',
                'rule_id' => (int) $rules['seed-rule-acme-cmp-roas']->id,
                'triggered_by_user_id' => (int) $acmeAdmin->id,
                'run_mode' => 'auto',
                'matched_count' => 1,
                'executed_count' => 1,
                'skipped_count' => 0,
                'failed_count' => 0,
                'preview_items' => [
                    [
                        'entity_type' => 'campaign',
                        'entity_id' => (int) $cmp1001->id,
                        'entity_name' => $cmp1001->name,
                        'label' => $cmp1001->name,
                        'ad_account_id' => (int) $acc1001->id,
                        'ad_account_name' => $acc1001->name,
                        'campaign_id' => (int) $cmp1001->id,
                        'campaign_name' => $cmp1001->name,
                        'action' => 'adjust_budget_pct',
                        'field' => 'daily_budget',
                        'before_value' => '109.09',
                        'after_value' => '120.00',
                        'status' => 'executed',
                        'skipped' => false,
                        'cooldown_skipped' => false,
                        'reason' => null,
                        'metrics' => [
                            'spend' => '842.50',
                            'sales' => '3480.20',
                            'roas' => '4.1308',
                            'acos' => '24.21',
                            'cpc' => '0.7900',
                            'ctr' => '1.12',
                            'cvr' => '11.40',
                            'clicks' => 1066,
                            'impressions' => 95180,
                            'orders' => 122,
                        ],
                        'matched_conditions' => [
                            ['metric' => 'roas', 'operator' => 'gte', 'threshold' => '3.5', 'actual' => '4.1308'],
                            ['metric' => 'spend', 'operator' => 'gte', 'threshold' => '100', 'actual' => '842.50'],
                        ],
                    ],
                ],
                'status' => 'completed',
                'decided_by_user_id' => null,
                'decision_note' => null,
                'decided_at' => null,
                'error_message' => null,
                'started_at' => '2026-12-06 06:00:00',
                'finished_at' => '2026-12-06 06:00:02',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-run-acme-pending-approval',
                'rule_id' => (int) $rules['seed-rule-acme-kw-acos']->id,
                'triggered_by_user_id' => (int) $acmeOperator->id,
                'run_mode' => 'approval',
                'matched_count' => 2,
                'executed_count' => 0,
                'skipped_count' => 0,
                'failed_count' => 0,
                'preview_items' => [
                    [
                        'entity_type' => 'keyword',
                        'entity_id' => (int) $kw01->id,
                        'entity_name' => $kw01->keyword_text,
                        'label' => $kw01->keyword_text,
                        'ad_account_id' => (int) $acc1001->id,
                        'ad_account_name' => $acc1001->name,
                        'campaign_id' => (int) $cmp1002->id,
                        'campaign_name' => $cmp1002->name,
                        'action' => 'adjust_bid_pct',
                        'field' => 'bid',
                        'before_value' => (string) $kw01->bid,
                        'after_value' => '1.1475',
                        'status' => 'pending_approval',
                        'skipped' => false,
                        'cooldown_skipped' => false,
                        'reason' => null,
                        'metrics' => [
                            'spend' => '164.80',
                            'sales' => '462.40',
                            'roas' => '2.8058',
                            'acos' => '35.64',
                            'cpc' => '1.3184',
                            'ctr' => '0.94',
                            'cvr' => '8.80',
                            'clicks' => 125,
                            'impressions' => 13298,
                            'orders' => 11,
                        ],
                        'matched_conditions' => [
                            ['metric' => 'acos', 'operator' => 'gt', 'threshold' => '30', 'actual' => '35.64'],
                            ['metric' => 'clicks', 'operator' => 'gte', 'threshold' => '10', 'actual' => '125'],
                        ],
                    ],
                    [
                        'entity_type' => 'keyword',
                        'entity_id' => (int) $kw02->id,
                        'entity_name' => $kw02->keyword_text,
                        'label' => $kw02->keyword_text,
                        'ad_account_id' => (int) $acc1001->id,
                        'ad_account_name' => $acc1001->name,
                        'campaign_id' => (int) $cmp1002->id,
                        'campaign_name' => $cmp1002->name,
                        'action' => 'adjust_bid_pct',
                        'field' => 'bid',
                        'before_value' => (string) $kw02->bid,
                        'after_value' => '1.0625',
                        'status' => 'pending_approval',
                        'skipped' => false,
                        'cooldown_skipped' => false,
                        'reason' => null,
                        'metrics' => [
                            'spend' => '118.40',
                            'sales' => '348.20',
                            'roas' => '2.9409',
                            'acos' => '34.00',
                            'cpc' => '1.2206',
                            'ctr' => '0.88',
                            'cvr' => '9.28',
                            'clicks' => 97,
                            'impressions' => 11023,
                            'orders' => 9,
                        ],
                        'matched_conditions' => [
                            ['metric' => 'acos', 'operator' => 'gt', 'threshold' => '30', 'actual' => '34.00'],
                            ['metric' => 'clicks', 'operator' => 'gte', 'threshold' => '10', 'actual' => '97'],
                        ],
                    ],
                ],
                'status' => 'pending_approval',
                'decided_by_user_id' => null,
                'decision_note' => null,
                'decided_at' => null,
                'error_message' => null,
                'started_at' => '2026-12-06 18:00:00',
                'finished_at' => null,
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-run-acme-previewed',
                'rule_id' => (int) $rules['seed-rule-acme-st-negate']->id,
                'triggered_by_user_id' => (int) $acmeOperator->id,
                'run_mode' => 'dry_run',
                'matched_count' => 2,
                'executed_count' => 0,
                'skipped_count' => 1,
                'failed_count' => 0,
                'preview_items' => [
                    [
                        'entity_type' => 'search_term',
                        'entity_id' => (int) ($searchTermAcme?->id ?? 1),
                        'entity_name' => (string) ($searchTermAcme?->search_term ?? 'cheap hotel pillow bulk'),
                        'label' => (string) ($searchTermAcme?->search_term ?? 'cheap hotel pillow bulk'),
                        'ad_account_id' => (int) $acc1001->id,
                        'ad_account_name' => $acc1001->name,
                        'campaign_id' => (int) ($searchTermAcme?->campaign_id ?? $cmp1001->id),
                        'campaign_name' => $cmp1001->name,
                        'action' => 'add_negative_keyword',
                        'field' => 'negative_keyword',
                        'before_value' => 'none',
                        'after_value' => 'negative_exact',
                        'status' => 'previewed',
                        'skipped' => false,
                        'cooldown_skipped' => false,
                        'reason' => null,
                        'metrics' => [
                            'spend' => '24.60',
                            'sales' => '0.00',
                            'roas' => '0.0000',
                            'acos' => '0.00',
                            'cpc' => '0.8786',
                            'ctr' => '0.62',
                            'cvr' => '0.00',
                            'clicks' => 28,
                            'impressions' => 4516,
                            'orders' => 0,
                        ],
                        'matched_conditions' => [
                            ['metric' => 'clicks', 'operator' => 'gte', 'threshold' => '20', 'actual' => '28'],
                            ['metric' => 'orders', 'operator' => 'eq', 'threshold' => '0', 'actual' => '0'],
                        ],
                    ],
                    [
                        'entity_type' => 'search_term',
                        'entity_id' => (int) (($searchTermAcme?->id ?? 1) + 1),
                        'entity_name' => 'free sample sleep pillow',
                        'label' => 'free sample sleep pillow',
                        'ad_account_id' => (int) $acc1001->id,
                        'ad_account_name' => $acc1001->name,
                        'campaign_id' => (int) $cmp1001->id,
                        'campaign_name' => $cmp1001->name,
                        'action' => 'add_negative_keyword',
                        'field' => 'negative_keyword',
                        'before_value' => 'none',
                        'after_value' => 'none',
                        'status' => 'skipped',
                        'skipped' => true,
                        'cooldown_skipped' => true,
                        'reason' => 'cooldown_active',
                        'metrics' => [
                            'spend' => '19.80',
                            'sales' => '0.00',
                            'roas' => '0.0000',
                            'acos' => '0.00',
                            'cpc' => '0.8250',
                            'ctr' => '0.58',
                            'cvr' => '0.00',
                            'clicks' => 24,
                            'impressions' => 4138,
                            'orders' => 0,
                        ],
                        'matched_conditions' => [
                            ['metric' => 'clicks', 'operator' => 'gte', 'threshold' => '20', 'actual' => '24'],
                            ['metric' => 'orders', 'operator' => 'eq', 'threshold' => '0', 'actual' => '0'],
                        ],
                    ],
                ],
                'status' => 'previewed',
                'decided_by_user_id' => null,
                'decision_note' => null,
                'decided_at' => null,
                'error_message' => null,
                'started_at' => '2026-12-06 08:00:00',
                'finished_at' => '2026-12-06 08:00:01',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-run-acme-rejected',
                'rule_id' => (int) $rules['seed-rule-acme-item-1p']->id,
                'triggered_by_user_id' => (int) $acmeAdmin->id,
                'run_mode' => 'approval',
                'matched_count' => 1,
                'executed_count' => 0,
                'skipped_count' => 0,
                'failed_count' => 0,
                'preview_items' => [
                    [
                        'entity_type' => 'item',
                        'entity_id' => (int) $itemAcme13->id,
                        'entity_name' => $itemAcme13->title,
                        'label' => $itemAcme13->title,
                        'ad_account_id' => (int) $acc1003->id,
                        'ad_account_name' => $acc1003->name,
                        'campaign_id' => (int) $cmp1006->id,
                        'campaign_name' => $cmp1006->name,
                        'action' => 'pause',
                        'field' => 'status',
                        'before_value' => 'enabled',
                        'after_value' => 'paused',
                        'status' => 'pending_approval',
                        'skipped' => false,
                        'cooldown_skipped' => false,
                        'reason' => null,
                        'metrics' => [
                            'spend' => '312.40',
                            'sales' => '820.10',
                            'roas' => '2.6252',
                            'acos' => '38.09',
                            'cpc' => '1.1500',
                            'ctr' => '0.78',
                            'cvr' => '7.50',
                            'clicks' => 271,
                            'impressions' => 34744,
                            'orders' => 20,
                        ],
                        'matched_conditions' => [
                            ['metric' => 'acos', 'operator' => 'gt', 'threshold' => '35', 'actual' => '38.09'],
                        ],
                    ],
                ],
                'status' => 'rejected',
                'decided_by_user_id' => (int) $acmeAdmin->id,
                'decision_note' => 'Holding off pause during 1P promotional event window.',
                'decided_at' => '2026-12-06 12:15:00',
                'error_message' => null,
                'started_at' => '2026-12-06 12:00:00',
                'finished_at' => '2026-12-06 12:15:00',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-run-nova-completed',
                'rule_id' => (int) $rules['seed-rule-nova-kw-bid']->id,
                'triggered_by_user_id' => (int) $novaAdmin->id,
                'run_mode' => 'auto',
                'matched_count' => 1,
                'executed_count' => 1,
                'skipped_count' => 0,
                'failed_count' => 0,
                'preview_items' => [
                    [
                        'entity_type' => 'keyword',
                        'entity_id' => (int) $kwNova24->id,
                        'entity_name' => $kwNova24->keyword_text,
                        'label' => $kwNova24->keyword_text,
                        'ad_account_id' => (int) $novaAcc2001->id,
                        'ad_account_name' => $novaAcc2001->name,
                        'campaign_id' => (int) $cmpNova2001->id,
                        'campaign_name' => $cmpNova2001->name,
                        'action' => 'adjust_bid_pct',
                        'field' => 'bid',
                        'before_value' => '1.3214',
                        'after_value' => (string) $kwNova24->bid,
                        'status' => 'executed',
                        'skipped' => false,
                        'cooldown_skipped' => false,
                        'reason' => null,
                        'metrics' => [
                            'spend' => '195.20',
                            'sales' => '748.50',
                            'roas' => '3.8345',
                            'acos' => '26.08',
                            'cpc' => '1.3500',
                            'ctr' => '1.18',
                            'cvr' => '12.20',
                            'clicks' => 145,
                            'impressions' => 12288,
                            'orders' => 18,
                        ],
                        'matched_conditions' => [
                            ['metric' => 'roas', 'operator' => 'gte', 'threshold' => '3.0', 'actual' => '3.8345'],
                        ],
                    ],
                ],
                'status' => 'completed',
                'decided_by_user_id' => null,
                'decision_note' => null,
                'decided_at' => null,
                'error_message' => null,
                'started_at' => '2026-12-06 16:00:00',
                'finished_at' => '2026-12-06 16:00:02',
            ],
        ];

        foreach ($definitions as $def) {
            AutomationRuleRun::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'rule_id' => $def['rule_id'],
                    'triggered_by_user_id' => $def['triggered_by_user_id'],
                    'run_mode' => $def['run_mode'],
                    'matched_count' => $def['matched_count'],
                    'executed_count' => $def['executed_count'],
                    'skipped_count' => $def['skipped_count'],
                    'failed_count' => $def['failed_count'],
                    'preview_items' => $def['preview_items'],
                    'status' => $def['status'],
                    'decided_by_user_id' => $def['decided_by_user_id'],
                    'decision_note' => $def['decision_note'],
                    'decided_at' => $def['decided_at'],
                    'error_message' => $def['error_message'],
                    'started_at' => $def['started_at'],
                    'finished_at' => $def['finished_at'],
                ],
            );
        }
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $campaigns
     */
    private function seedDaypartingSchedules(
        Tenant $acme,
        Tenant $nova,
        array $accounts,
        array $campaigns,
        DaypartingService $daypartingService,
    ): void {
        $peakMatrix = $this->buildRealisticHourlyMatrix(peakBonus: '0.1500', weekendBonus: '0.0500');
        $budgetMatrix = $this->buildRealisticHourlyMatrix(peakBonus: '0.2000', weekendBonus: '0.1000');
        $flatMatrix = $this->buildRealisticHourlyMatrix(peakBonus: '0.0000', weekendBonus: '0.0000');

        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-dayparting-acme-1001-bid',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1001']->id,
                'name' => 'US Home Bedding Auto - PST Peak Bid Multiplier',
                'timezone' => 'America/Los_Angeles',
                'mode' => 'bid_multiplier',
                'hourly_matrix' => $peakMatrix,
                'base_daily_budget' => null,
                'base_bid_snapshot' => null,
                'last_applied_multiplier' => '1.1500',
                'is_enabled' => true,
                'last_applied_hour' => '2026-12-06T14@America/Los_Angeles',
                'last_applied_at' => '2026-12-06 22:00:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-dayparting-acme-1002-budget',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1002']->id,
                'name' => 'US Home Pillows Exact - EST Budget Pacing',
                'timezone' => 'America/New_York',
                'mode' => 'budget_pacing',
                'hourly_matrix' => $budgetMatrix,
                'base_daily_budget' => '150.00',
                'base_bid_snapshot' => null,
                'last_applied_multiplier' => '1.2000',
                'is_enabled' => true,
                'last_applied_hour' => '2026-12-06T17@America/New_York',
                'last_applied_at' => '2026-12-06 22:00:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-dayparting-acme-1006-bid',
                'ad_account_id' => (int) $accounts['WM-ACC-1003']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1006']->id,
                'name' => 'US Pro 1P Power Tools - Standby Schedule',
                'timezone' => 'America/Los_Angeles',
                'mode' => 'bid_multiplier',
                'hourly_matrix' => $flatMatrix,
                'base_daily_budget' => null,
                'base_bid_snapshot' => null,
                'last_applied_multiplier' => null,
                'is_enabled' => false,
                'last_applied_hour' => null,
                'last_applied_at' => null,
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-dayparting-nova-2001-bid',
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'campaign_id' => (int) $campaigns['CMP-NOVA-2001']->id,
                'name' => 'Nova Oral Care - EST Peak Bid Boost',
                'timezone' => 'America/New_York',
                'mode' => 'bid_multiplier',
                'hourly_matrix' => $peakMatrix,
                'base_daily_budget' => null,
                'base_bid_snapshot' => null,
                'last_applied_multiplier' => '1.1500',
                'is_enabled' => true,
                'last_applied_hour' => '2026-12-06T17@America/New_York',
                'last_applied_at' => '2026-12-06 22:00:00',
            ],
        ];

        foreach ($definitions as $def) {
            DaypartingSchedule::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'ad_account_id' => $def['ad_account_id'],
                    'campaign_id' => $def['campaign_id'],
                    'name' => $def['name'],
                    'timezone' => $def['timezone'],
                    'mode' => $def['mode'],
                    'hourly_matrix' => $def['hourly_matrix'],
                    'base_daily_budget' => $def['base_daily_budget'],
                    'base_bid_snapshot' => $def['base_bid_snapshot'],
                    'last_applied_multiplier' => $def['last_applied_multiplier'],
                    'is_enabled' => $def['is_enabled'],
                    'last_applied_hour' => $def['last_applied_hour'],
                    'last_applied_at' => $def['last_applied_at'],
                ],
            );
        }

        foreach (['CMP-ACME-1001', 'CMP-ACME-1002', 'CMP-ACME-1006', 'CMP-NOVA-2001'] as $extId) {
            $daypartingService->syncCampaignFlag($campaigns[$extId]);
        }
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @return array<string, AlertRule>
     */
    private function seedAlertRules(Tenant $acme, Tenant $nova, array $accounts): array
    {
        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-rule-acme-burn-rate',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'name' => 'US Home 3P Daily Burn Rate Circuit Breaker',
                'metric_type' => 'burn_rate',
                'severity' => 'critical',
                'threshold_value' => '120.0000',
                'comparison_window_hours' => 24,
                'auto_circuit_break' => true,
                'channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=acme_mock_token_1234567890',
                'webhook_secret' => 'SECacme9876543210secret',
                'cooldown_minutes' => 60,
                'is_enabled' => true,
                'last_triggered_at' => '2026-12-06 16:30:00',
                'extra_config' => ['notify_on_circuit_break' => true],
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-rule-acme-cpc-spike',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'name' => 'US Home 3P CPC Spike Monitor (+35%)',
                'metric_type' => 'cpc_spike',
                'severity' => 'warning',
                'threshold_value' => '35.0000',
                'comparison_window_hours' => 24,
                'auto_circuit_break' => false,
                'channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=acme_mock_token_1234567890',
                'webhook_secret' => null,
                'cooldown_minutes' => 120,
                'is_enabled' => true,
                'last_triggered_at' => '2026-12-06 14:15:00',
                'extra_config' => ['baseline_days' => 7],
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-rule-acme-api-failure',
                'ad_account_id' => null,
                'name' => 'Acme Tenant-Wide Platform API Failure Alert',
                'metric_type' => 'api_failure',
                'severity' => 'critical',
                'threshold_value' => '3.0000',
                'comparison_window_hours' => 24,
                'auto_circuit_break' => false,
                'channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=acme_mock_token_1234567890',
                'webhook_secret' => 'SECacme9876543210secret',
                'cooldown_minutes' => 30,
                'is_enabled' => true,
                'last_triggered_at' => '2026-12-06 11:45:00',
                'extra_config' => ['include_rate_limit' => true],
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-rule-acme-cvr-drop',
                'ad_account_id' => (int) $accounts['WM-ACC-1003']->id,
                'name' => 'US Pro 1P CVR Drop Early Warning (-25%)',
                'metric_type' => 'cvr_drop',
                'severity' => 'warning',
                'threshold_value' => '25.0000',
                'comparison_window_hours' => 48,
                'auto_circuit_break' => false,
                'channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=acme_mock_token_1234567890',
                'webhook_secret' => null,
                'cooldown_minutes' => 60,
                'is_enabled' => true,
                'last_triggered_at' => '2026-12-06 10:00:00',
                'extra_config' => ['baseline_days' => 7],
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-alert-rule-nova-burn-rate',
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'name' => 'Nova US 3P Burn Rate Circuit Breaker',
                'metric_type' => 'burn_rate',
                'severity' => 'critical',
                'threshold_value' => '115.0000',
                'comparison_window_hours' => 24,
                'auto_circuit_break' => true,
                'channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=nova_mock_token_0987654321',
                'webhook_secret' => 'SECnova1234567890secret',
                'cooldown_minutes' => 60,
                'is_enabled' => true,
                'last_triggered_at' => '2026-12-06 15:00:00',
                'extra_config' => null,
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-alert-rule-nova-cpc-spike',
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'name' => 'Nova US 3P CPC Spike Watch',
                'metric_type' => 'cpc_spike',
                'severity' => 'warning',
                'threshold_value' => '30.0000',
                'comparison_window_hours' => 24,
                'auto_circuit_break' => false,
                'channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=nova_mock_token_0987654321',
                'webhook_secret' => null,
                'cooldown_minutes' => 60,
                'is_enabled' => true,
                'last_triggered_at' => '2026-12-06 13:00:00',
                'extra_config' => null,
            ],
        ];

        $seeded = [];

        foreach ($definitions as $def) {
            /** @var AlertRule $rule */
            $rule = AlertRule::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'ad_account_id' => $def['ad_account_id'],
                    'name' => $def['name'],
                    'metric_type' => $def['metric_type'],
                    'severity' => $def['severity'],
                    'threshold_value' => $def['threshold_value'],
                    'comparison_window_hours' => $def['comparison_window_hours'],
                    'auto_circuit_break' => $def['auto_circuit_break'],
                    'channel' => $def['channel'],
                    'delivery_mode' => $def['delivery_mode'],
                    'webhook_url_encrypted' => $def['webhook_url'],
                    'webhook_secret_encrypted' => $def['webhook_secret'],
                    'cooldown_minutes' => $def['cooldown_minutes'],
                    'is_enabled' => $def['is_enabled'],
                    'last_triggered_at' => $def['last_triggered_at'],
                    'extra_config' => $def['extra_config'],
                    'deleted_at' => null,
                ],
            );

            $seeded[$def['seed_key']] = $rule;
        }

        return $seeded;
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $campaigns
     * @param  array<string, AlertRule>  $alertRules
     */
    private function seedAlertLogs(
        Tenant $acme,
        Tenant $nova,
        array $accounts,
        array $campaigns,
        array $alertRules,
    ): void {
        $acmeMasked = 'https://oapi.dingtalk.com/robot/send?access_token=acme****7890';
        $novaMasked = 'https://oapi.dingtalk.com/robot/send?access_token=nova****4321';

        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-log-acme-burn-rate',
                'alert_rule_id' => (int) $alertRules['seed-alert-rule-acme-burn-rate']->id,
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1002']->id,
                'metric_type' => 'burn_rate',
                'severity' => 'critical',
                'title' => '[CRITICAL] Burn Rate Exceeded 120% on Acme Home 3P',
                'message' => 'Daily spend velocity reached 128.40% of configured budget ($231.12 vs $180.00 daily budget). Circuit breaker paused runaway campaign.',
                'metric_snapshot' => [
                    'observed_value' => '128.4000',
                    'threshold_value' => '120.0000',
                    'daily_spend' => '231.12',
                    'daily_budget' => '180.00',
                    'unit' => '%',
                ],
                'circuit_breaker_applied' => true,
                'delivery_channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_target_masked' => $acmeMasked,
                'delivery_status' => 'mock_sent',
                'http_status' => 200,
                'response_receipt' => [
                    'mock_sink' => true,
                    'errcode' => 0,
                    'errmsg' => 'ok (mock sink)',
                    'target_masked' => $acmeMasked,
                ],
                'error_message' => null,
                'triggered_at' => '2026-12-06 16:30:00',
                'sent_at' => '2026-12-06 16:30:01',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-log-acme-cpc-spike',
                'alert_rule_id' => (int) $alertRules['seed-alert-rule-acme-cpc-spike']->id,
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1001']->id,
                'metric_type' => 'cpc_spike',
                'severity' => 'warning',
                'title' => '[WARNING] CPC Spike +41.20% on Acme Home 3P',
                'message' => 'Recent 24h CPC ($1.13) rose 41.20% above 7-day baseline ($0.80), exceeding 35% threshold.',
                'metric_snapshot' => [
                    'observed_value' => '41.2000',
                    'threshold_value' => '35.0000',
                    'recent_cpc' => '1.1300',
                    'baseline_cpc' => '0.8000',
                    'unit' => '%',
                ],
                'circuit_breaker_applied' => false,
                'delivery_channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_target_masked' => $acmeMasked,
                'delivery_status' => 'mock_sent',
                'http_status' => 200,
                'response_receipt' => [
                    'mock_sink' => true,
                    'errcode' => 0,
                    'errmsg' => 'ok (mock sink)',
                    'target_masked' => $acmeMasked,
                ],
                'error_message' => null,
                'triggered_at' => '2026-12-06 14:15:00',
                'sent_at' => '2026-12-06 14:15:01',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-log-acme-api-failure',
                'alert_rule_id' => (int) $alertRules['seed-alert-rule-acme-api-failure']->id,
                'ad_account_id' => null,
                'campaign_id' => null,
                'metric_type' => 'api_failure',
                'severity' => 'critical',
                'title' => '[CRITICAL] Walmart Connect Sync Failures Reached 4 in 24h',
                'message' => '4 failed platform API sync attempts recorded in audit logs within the last 24 hours (threshold: 3).',
                'metric_snapshot' => [
                    'observed_value' => '4.0000',
                    'threshold_value' => '3.0000',
                    'failed_sync_count' => 4,
                    'window_hours' => 24,
                ],
                'circuit_breaker_applied' => false,
                'delivery_channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_target_masked' => $acmeMasked,
                'delivery_status' => 'mock_sent',
                'http_status' => 200,
                'response_receipt' => [
                    'mock_sink' => true,
                    'errcode' => 0,
                    'errmsg' => 'ok (mock sink)',
                    'target_masked' => $acmeMasked,
                ],
                'error_message' => null,
                'triggered_at' => '2026-12-06 11:45:00',
                'sent_at' => '2026-12-06 11:45:01',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-alert-log-acme-cvr-drop',
                'alert_rule_id' => (int) $alertRules['seed-alert-rule-acme-cvr-drop']->id,
                'ad_account_id' => (int) $accounts['WM-ACC-1003']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1006']->id,
                'metric_type' => 'cvr_drop',
                'severity' => 'warning',
                'title' => '[WARNING] CVR Dropped -28.50% on Acme Pro 1P',
                'message' => '48h conversion rate (6.44%) fell 28.50% vs 7-day baseline (9.01%).',
                'metric_snapshot' => [
                    'observed_value' => '28.5000',
                    'threshold_value' => '25.0000',
                    'recent_cvr' => '6.44',
                    'baseline_cvr' => '9.01',
                    'unit' => '%',
                ],
                'circuit_breaker_applied' => false,
                'delivery_channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_target_masked' => $acmeMasked,
                'delivery_status' => 'mock_sent',
                'http_status' => 200,
                'response_receipt' => [
                    'mock_sink' => true,
                    'errcode' => 0,
                    'errmsg' => 'ok (mock sink)',
                    'target_masked' => $acmeMasked,
                ],
                'error_message' => null,
                'triggered_at' => '2026-12-06 10:00:00',
                'sent_at' => '2026-12-06 10:00:01',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-alert-log-nova-burn-rate',
                'alert_rule_id' => (int) $alertRules['seed-alert-rule-nova-burn-rate']->id,
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'campaign_id' => (int) $campaigns['CMP-NOVA-2001']->id,
                'metric_type' => 'burn_rate',
                'severity' => 'critical',
                'title' => '[CRITICAL] Nova US 3P Daily Burn Rate 118.50%',
                'message' => 'Daily spend velocity reached 118.50% against $160.00 daily budget; circuit breaker triggered.',
                'metric_snapshot' => [
                    'observed_value' => '118.5000',
                    'threshold_value' => '115.0000',
                    'daily_spend' => '189.60',
                    'daily_budget' => '160.00',
                    'unit' => '%',
                ],
                'circuit_breaker_applied' => true,
                'delivery_channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_target_masked' => $novaMasked,
                'delivery_status' => 'mock_sent',
                'http_status' => 200,
                'response_receipt' => [
                    'mock_sink' => true,
                    'errcode' => 0,
                    'errmsg' => 'ok (mock sink)',
                    'target_masked' => $novaMasked,
                ],
                'error_message' => null,
                'triggered_at' => '2026-12-06 15:00:00',
                'sent_at' => '2026-12-06 15:00:01',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-alert-log-nova-cpc-spike',
                'alert_rule_id' => (int) $alertRules['seed-alert-rule-nova-cpc-spike']->id,
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'campaign_id' => (int) $campaigns['CMP-NOVA-2002']->id,
                'metric_type' => 'cpc_spike',
                'severity' => 'warning',
                'title' => '[WARNING] Nova US 3P CPC Spike +33.40%',
                'message' => 'Recent CPC ($1.76) exceeded baseline ($1.32) by 33.40%.',
                'metric_snapshot' => [
                    'observed_value' => '33.4000',
                    'threshold_value' => '30.0000',
                    'recent_cpc' => '1.7600',
                    'baseline_cpc' => '1.3200',
                    'unit' => '%',
                ],
                'circuit_breaker_applied' => false,
                'delivery_channel' => 'dingtalk',
                'delivery_mode' => 'mock',
                'webhook_target_masked' => $novaMasked,
                'delivery_status' => 'mock_sent',
                'http_status' => 200,
                'response_receipt' => [
                    'mock_sink' => true,
                    'errcode' => 0,
                    'errmsg' => 'ok (mock sink)',
                    'target_masked' => $novaMasked,
                ],
                'error_message' => null,
                'triggered_at' => '2026-12-06 13:00:00',
                'sent_at' => '2026-12-06 13:00:01',
            ],
        ];

        foreach ($definitions as $def) {
            AlertLog::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $def['tenant_id'],
                    'seed_key' => $def['seed_key'],
                ],
                [
                    'alert_rule_id' => $def['alert_rule_id'],
                    'ad_account_id' => $def['ad_account_id'],
                    'campaign_id' => $def['campaign_id'],
                    'metric_type' => $def['metric_type'],
                    'severity' => $def['severity'],
                    'title' => $def['title'],
                    'message' => $def['message'],
                    'metric_snapshot' => $def['metric_snapshot'],
                    'circuit_breaker_applied' => $def['circuit_breaker_applied'],
                    'delivery_channel' => $def['delivery_channel'],
                    'delivery_mode' => $def['delivery_mode'],
                    'webhook_target_masked' => $def['webhook_target_masked'],
                    'delivery_status' => $def['delivery_status'],
                    'http_status' => $def['http_status'],
                    'response_receipt' => $def['response_receipt'],
                    'error_message' => $def['error_message'],
                    'triggered_at' => $def['triggered_at'],
                    'sent_at' => $def['sent_at'],
                ],
            );
        }
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $campaigns
     */
    private function seedAdCreatives(
        Tenant $acme,
        Tenant $nova,
        array $accounts,
        array $campaigns,
        CreativeReviewService $creativeReviewService,
    ): void {
        $definitions = [
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-sb-approved',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1003']->id,
                'creative_type' => 'sb_banner',
                'name' => 'Acme Home Fall Bedding Hero Banner',
                'headline' => 'Cooling Memory Foam Pillows Built for Sleep',
                'brand_name' => 'Acme Home',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-home-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/sb-bedding-hero-1200x628.png',
                'media_meta' => [
                    'width' => 1200,
                    'height' => 628,
                    'file_size_kb' => 480,
                    'format' => 'png',
                    'mime_type' => 'image/png',
                ],
                'click_url' => 'https://www.walmart.com/brand/acme-home-bedding',
                'review_status' => 'approved',
                'rejection_reason' => null,
                'submitted_at' => '2026-12-04 09:00:00',
                'reviewed_at' => '2026-12-04 15:30:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-sb-rejected',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1003']->id,
                'creative_type' => 'sb_banner',
                'name' => 'Acme Home Promo Banner v1',
                'headline' => '#1 Guaranteed Best Sleep Pillows',
                'brand_name' => 'Acme Home',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-home-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/sb-bedding-promo-900x450.png',
                'media_meta' => [
                    'width' => 900,
                    'height' => 450,
                    'file_size_kb' => 360,
                    'format' => 'png',
                    'mime_type' => 'image/png',
                ],
                'click_url' => 'https://www.walmart.com/brand/acme-home-bedding',
                'review_status' => 'rejected',
                'rejection_reason' => 'Headline contains prohibited claim (#1) and banner resolution below 1200x628',
                'submitted_at' => '2026-12-05 10:00:00',
                'reviewed_at' => '2026-12-05 14:20:00',
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-sv-pending',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => null,
                'creative_type' => 'sv_video',
                'name' => 'Acme Home Cooling Blanket Unboxing 18s',
                'headline' => 'Breathable Cooling Comfort All Night Long',
                'brand_name' => 'Acme Home',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-home-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/sv-cooling-blanket-1080p.mp4',
                'media_meta' => [
                    'width' => 1920,
                    'height' => 1080,
                    'aspect_ratio' => '16:9',
                    'duration_sec' => 18,
                    'file_size_kb' => 24500,
                    'format' => 'mp4',
                    'mime_type' => 'video/mp4',
                ],
                'click_url' => 'https://www.walmart.com/ip/acme-cooling-blanket/1002',
                'review_status' => 'pending_review',
                'rejection_reason' => null,
                'submitted_at' => '2026-12-06 11:00:00',
                'reviewed_at' => null,
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-sv-draft',
                'ad_account_id' => (int) $accounts['WM-ACC-1001']->id,
                'campaign_id' => null,
                'creative_type' => 'sv_video',
                'name' => 'Acme Home Ergonomic Pillow Demo 15s',
                'headline' => 'Contoured Cervical Support for Side Sleepers',
                'brand_name' => 'Acme Home',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-home-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/sv-ergonomic-pillow-720p.mp4',
                'media_meta' => [
                    'width' => 1280,
                    'height' => 720,
                    'aspect_ratio' => '16:9',
                    'duration_sec' => 15,
                    'file_size_kb' => 16200,
                    'format' => 'mp4',
                    'mime_type' => 'video/mp4',
                ],
                'click_url' => 'https://www.walmart.com/ip/acme-ergonomic-pillow/1001',
                'review_status' => 'draft',
                'rejection_reason' => null,
                'submitted_at' => null,
                'reviewed_at' => null,
            ],
            [
                'tenant_id' => $acme->id,
                'seed_key' => 'seed-creative-acme-1p-approved',
                'ad_account_id' => (int) $accounts['WM-ACC-1003']->id,
                'campaign_id' => (int) $campaigns['CMP-ACME-1007']->id,
                'creative_type' => 'sb_banner',
                'name' => 'Acme Pro 1P Workshop Tools Banner',
                'headline' => 'Heavy-Duty Brushless Tools for Job Sites',
                'brand_name' => 'Acme Pro',
                'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-pro-logo.png',
                'media_url' => 'https://cdn.acmecommerce.example/creatives/sb-acme-pro-1200x628.jpg',
                'media_meta' => [
                    'width' => 1200,
                    'height' => 628,
                    'file_size_kb' => 610,
                    'format' => 'jpg',
                    'mime_type' => 'image/jpeg',
                ],
                'click_url' => 'https://www.walmart.com/brand/acme-pro-tools',
                'review_status' => 'approved',
                'rejection_reason' => null,
                'submitted_at' => '2026-12-03 08:30:00',
                'reviewed_at' => '2026-12-03 14:10:00',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-creative-nova-sv-approved',
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'campaign_id' => (int) $campaigns['CMP-NOVA-2002']->id,
                'creative_type' => 'sv_video',
                'name' => 'Nova Sonic Toothbrush Clean Routine 20s',
                'headline' => '40,000 VPM Sonic Clean Every Morning',
                'brand_name' => 'Nova Essentials',
                'logo_url' => 'https://cdn.novabrands.example/assets/nova-logo.png',
                'media_url' => 'https://cdn.novabrands.example/creatives/sv-sonic-brush-1080p.mp4',
                'media_meta' => [
                    'width' => 1920,
                    'height' => 1080,
                    'aspect_ratio' => '16:9',
                    'duration_sec' => 20,
                    'file_size_kb' => 28400,
                    'format' => 'mp4',
                    'mime_type' => 'video/mp4',
                ],
                'click_url' => 'https://www.walmart.com/ip/nova-sonic-toothbrush/4001',
                'review_status' => 'approved',
                'rejection_reason' => null,
                'submitted_at' => '2026-12-04 10:00:00',
                'reviewed_at' => '2026-12-04 17:00:00',
            ],
            [
                'tenant_id' => $nova->id,
                'seed_key' => 'seed-creative-nova-sv-pending',
                'ad_account_id' => (int) $accounts['NOVA-ACC-2001']->id,
                'campaign_id' => (int) $campaigns['CMP-NOVA-2002']->id,
                'creative_type' => 'sv_video',
                'name' => 'Nova Water Flosser Travel Demo 12s',
                'headline' => 'Cordless Water Flosser for Daily Oral Care',
                'brand_name' => 'Nova Essentials',
                'logo_url' => 'https://cdn.novabrands.example/assets/nova-logo.png',
                'media_url' => 'https://cdn.novabrands.example/creatives/sv-water-flosser-720p.mp4',
                'media_meta' => [
                    'width' => 1280,
                    'height' => 720,
                    'aspect_ratio' => '16:9',
                    'duration_sec' => 12,
                    'file_size_kb' => 13800,
                    'format' => 'mp4',
                    'mime_type' => 'video/mp4',
                ],
                'click_url' => 'https://www.walmart.com/ip/nova-water-flosser/4002',
                'review_status' => 'pending_review',
                'rejection_reason' => null,
                'submitted_at' => '2026-12-06 13:30:00',
                'reviewed_at' => null,
            ],
        ];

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

            AdCreative::withoutGlobalScopes()->withTrashed()->updateOrCreate(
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
                    'review_status' => $def['review_status'],
                    'rejection_reason' => $def['rejection_reason'],
                    'submitted_at' => $def['submitted_at'],
                    'reviewed_at' => $def['reviewed_at'],
                    'deleted_at' => null,
                ],
            );
        }
    }

    /**
     * @return list<list<string>>
     */
    private function buildRealisticHourlyMatrix(string $peakBonus, string $weekendBonus): array
    {
        $matrix = [];

        for ($day = 0; $day < 7; $day++) {
            $row = [];
            $isWeekend = $day >= 5;

            for ($hour = 0; $hour < 24; $hour++) {
                $base = match (true) {
                    $hour <= 5 => '0.6500',
                    $hour <= 8 => '0.8500',
                    $hour <= 11 => '1.0500',
                    $hour <= 16 => bcadd('1.0000', $peakBonus, 4),
                    $hour <= 21 => bcadd('1.1000', $peakBonus, 4),
                    default => '0.8000',
                };

                if ($isWeekend && bccomp($weekendBonus, '0.0000', 4) > 0 && $hour >= 9 && $hour <= 21) {
                    $base = bcadd($base, $weekendBonus, 4);
                }

                $row[] = $base;
            }

            $matrix[] = $row;
        }

        return $matrix;
    }
}
