<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\AdPlatform\MultiplierCalculator;
use App\Domain\AdPlatform\RetailReadinessEvaluator;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Ads\AdMetricsAggregator;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdDailyMetric;
use App\Models\ExchangeRate;
use App\Models\SystemDictionary;
use App\Models\Tenant;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Database\Seeders\AdPlatformSeeder;
use Database\Seeders\ExchangeRateAndDictionarySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantAndOrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MetricsAndMultiplierBcMathTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private MetricsCalculator $metrics;

    private CurrencyConverter $currencyConverter;

    private MultiplierCalculator $multiplierCalculator;

    private WalmartRuleValidator $ruleValidator;

    private RetailReadinessEvaluator $readinessEvaluator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            AdPlatformSeeder::class,
            TenantAndOrganizationSeeder::class,
            ExchangeRateAndDictionarySeeder::class,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();

        $this->acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $this->nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $this->metrics = app(MetricsCalculator::class);
        $this->currencyConverter = app(CurrencyConverter::class);
        $this->currencyConverter->clearCache();
        $this->multiplierCalculator = app(MultiplierCalculator::class);
        $this->ruleValidator = app(WalmartRuleValidator::class);
        $this->readinessEvaluator = app(RetailReadinessEvaluator::class);
    }

    public function test_metrics_calculator_windows_half_up_rounding_and_divide_by_zero(): void
    {
        // Half-up rounding & canonical decimal parsing
        $this->assertSame('1.01', $this->metrics->roundHalfUp('1.005', 2));
        $this->assertSame('1.00', $this->metrics->roundHalfUp('1.0049', 2));
        $this->assertSame('-1.01', $this->metrics->roundHalfUp('-1.005', 2));
        $this->assertSame('0.00', $this->metrics->roundHalfUp('-0.0001', 2));
        $this->assertSame('1234.57', $this->metrics->normalizeDecimal('1,234.565', 2));
        $this->assertSame('0.0015', $this->metrics->normalizeDecimal('1.5e-3', 4));

        // Division half-up and divide-by-zero safety
        $this->assertSame('0.13', $this->metrics->divide('1', '8', 2));
        $this->assertSame('0.1250', $this->metrics->divide('1', '8', 4));
        $this->assertSame('0.6667', $this->metrics->divide('2', '3', 4));
        $this->assertSame('0.00', $this->metrics->divide('100.00', '0', 2));
        $this->assertSame('0.0000', $this->metrics->divide('100.00', '0.0000', 4));
        $this->assertSame('0.0000', $this->metrics->divide('100.00', '-5.00', 4));

        $raw = [
            'impressions' => 12345,
            'clicks' => 321,
            'spend' => '145.67',
            'advertised_sales_3d' => '310.15',
            'other_sales_3d' => '45.25',
            'orders_3d' => 14,
            'units_3d' => 16,
            'advertised_sales_14d' => '412.55',
            'other_sales_14d' => '88.45',
            'orders_14d' => 19,
            'units_14d' => 23,
            'advertised_sales_30d' => '490.00',
            'other_sales_30d' => '110.00',
            'orders_30d' => 24,
            'units_30d' => 29,
        ];

        $m3d = $this->metrics->computeWindowMetrics($raw, '3d', '2000.00');
        $this->assertSame(12345, $m3d['impressions']);
        $this->assertSame(321, $m3d['clicks']);
        $this->assertSame(14, $m3d['orders']);
        $this->assertSame(16, $m3d['units']);
        $this->assertSame('145.67', $m3d['spend']);
        $this->assertSame('310.15', $m3d['advertised_sales']);
        $this->assertSame('45.25', $m3d['other_sales']);
        $this->assertSame('355.40', $m3d['sales']);
        $this->assertSame('2.4398', $m3d['roas']);
        $this->assertSame('40.99', $m3d['acos']);
        $this->assertSame('7.28', $m3d['tacos']);
        $this->assertSame('2.60', $m3d['ctr']);
        $this->assertSame('0.4538', $m3d['cpc']);
        $this->assertSame('4.36', $m3d['cvr']);

        $m14d = $this->metrics->computeWindowMetrics($raw, '14d', '2000.00');
        $this->assertSame('501.00', $m14d['sales']);
        $this->assertSame('3.4393', $m14d['roas']);
        $this->assertSame('29.08', $m14d['acos']);
        $this->assertSame('7.28', $m14d['tacos']);
        $this->assertSame('5.92', $m14d['cvr']);

        $m30d = $this->metrics->computeWindowMetrics($raw, '30d', '2000.00');
        $this->assertSame('600.00', $m30d['sales']);
        $this->assertSame('4.1189', $m30d['roas']);
        $this->assertSame('24.28', $m30d['acos']);
        $this->assertSame('7.48', $m30d['cvr']);

        // Divide-by-zero metric row
        $zeros = $this->metrics->computeWindowMetrics([
            'impressions' => 0,
            'clicks' => 0,
            'spend' => '0',
            'advertised_sales_14d' => '0',
            'other_sales_14d' => '0',
            'orders_14d' => 0,
        ], '14d', '0.00');

        $this->assertSame('0.0000', $zeros['roas']);
        $this->assertSame('0.00', $zeros['acos']);
        $this->assertSame('0.00', $zeros['tacos']);
        $this->assertSame('0.00', $zeros['ctr']);
        $this->assertSame('0.0000', $zeros['cpc']);
        $this->assertSame('0.00', $zeros['cvr']);

        // Search-term fallback (sales_14d without advertised/other breakdown)
        $searchTermMetrics = $this->metrics->computeWindowMetrics([
            'impressions' => 1000,
            'clicks' => 50,
            'spend' => '25.00',
            'sales_14d' => '125.00',
            'orders_14d' => 5,
        ], '14d', null);
        $this->assertSame('125.00', $searchTermMetrics['advertised_sales']);
        $this->assertSame('0.00', $searchTermMetrics['other_sales']);
        $this->assertSame('125.00', $searchTermMetrics['sales']);
        $this->assertSame('0.00', $searchTermMetrics['tacos']);

        $this->expectException(InvalidArgumentException::class);
        $this->metrics->computeWindowMetrics($raw, '7d');
    }

    public function test_currency_converter_tenant_override_inverse_identity_and_usd_pivot(): void
    {
        // Identity rate
        $this->assertSame('1.0000', $this->currencyConverter->resolveRate('USD', 'USD', $this->acme->id, '2026-12-06'));
        $this->assertSame('1.0000', $this->currencyConverter->resolveRate('cad', 'CAD', $this->acme->id, '2026-12-06'));
        $this->assertSame('99.95', $this->currencyConverter->convert('99.945', 'MXN', 'MXN', $this->nova->id, '2026-12-06'));

        // Tenant override (Acme CAD->USD = 0.7250 vs global/Nova = 0.7220)
        $this->assertSame('0.7250', $this->currencyConverter->resolveRate('CAD', 'USD', $this->acme->id, '2026-12-06'));
        $this->assertSame('0.7220', $this->currencyConverter->resolveRate('CAD', 'USD', null, '2026-12-06'));
        $this->assertSame('0.7220', $this->currencyConverter->resolveRate('CAD', 'USD', $this->nova->id, '2026-12-06'));

        $this->assertSame('72.50', $this->currencyConverter->convert('100.00', 'CAD', 'USD', $this->acme->id, '2026-12-06'));
        $this->assertSame('72.20', $this->currencyConverter->convert('100.00', 'CAD', 'USD', $this->nova->id, '2026-12-06'));

        // Inverse lookup when only one direction exists (USD -> GBP = 0.8000 => GBP -> USD = 1.2500)
        ExchangeRate::query()->create([
            'tenant_id' => null,
            'from_currency' => 'USD',
            'to_currency' => 'GBP',
            'rate' => '0.8000',
            'effective_date' => '2026-12-01',
        ]);
        $this->currencyConverter->clearCache();

        $this->assertSame('1.2500', $this->currencyConverter->resolveRate('GBP', 'USD', null, '2026-12-06'));
        $this->assertSame('125.00', $this->currencyConverter->convert('100.00', 'GBP', 'USD', null, '2026-12-06'));

        // Cross-currency without direct/inverse pair throws on direct CurrencyConverter::resolveRate
        $caught = false;
        try {
            $this->currencyConverter->resolveRate('CAD', 'MXN', $this->acme->id, '2026-12-06');
        } catch (RuntimeException) {
            $caught = true;
        }
        $this->assertTrue($caught);

        // Two-step USD pivot via CurrencyConverter & end-to-end USD pivot inside AdMetricsAggregator
        $usdFromCad = $this->currencyConverter->convert('100.00', 'CAD', 'USD', $this->acme->id, '2026-12-06', 6);
        $mxnViaPivot = $this->currencyConverter->convert($usdFromCad, 'USD', 'MXN', $this->acme->id, '2026-12-06', 2);
        $this->assertSame('1460.88', $mxnViaPivot);

        $caAccount = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1004')->firstOrFail();
        $caCampaign = AdCampaign::withoutGlobalScopes()->create([
            'tenant_id' => $this->acme->id,
            'platform_id' => $caAccount->platform_id,
            'ad_account_id' => $caAccount->id,
            'external_id' => 'CMP-UNIT-CA-PIVOT',
            'name' => 'Unit CA Pivot Campaign',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'auto',
            'status' => 'enabled',
            'daily_budget' => '100.00',
            'total_budget' => '1000.00',
            'start_date' => '2026-12-01',
            'sync_state' => 'synced',
        ]);

        AdDailyMetric::withoutGlobalScopes()->create([
            'tenant_id' => $this->acme->id,
            'platform_id' => $caAccount->platform_id,
            'account_id' => $caAccount->id,
            'metric_date' => '2026-12-01',
            'entity_type' => 'campaign',
            'entity_id' => $caCampaign->id,
            'currency' => 'CAD',
            'impressions' => 1000,
            'clicks' => 50,
            'spend' => '100.00',
            'advertised_sales_3d' => '150.00',
            'other_sales_3d' => '30.00',
            'sales_3d' => '180.00',
            'orders_3d' => 4,
            'units_3d' => 4,
            'advertised_sales_14d' => '200.00',
            'other_sales_14d' => '50.00',
            'sales_14d' => '250.00',
            'orders_14d' => 5,
            'units_14d' => 6,
            'advertised_sales_30d' => '220.00',
            'other_sales_30d' => '60.00',
            'sales_30d' => '280.00',
            'orders_30d' => 6,
            'units_30d' => 7,
        ]);

        /** @var AdMetricsAggregator $aggregator */
        $aggregator = app(AdMetricsAggregator::class);
        $aggregated = app(TenantContext::class)->runInTenant(
            (int) $this->acme->id,
            static fn (): array => $aggregator->aggregateForEntities(
                entityType: 'campaign',
                entityIds: [$caCampaign->id],
                dateFrom: '2026-12-01',
                dateTo: '2026-12-01',
                window: '14d',
                displayCurrency: 'MXN',
                entityAccountMap: [$caCampaign->id => (int) $caAccount->id],
            ),
        );

        $this->assertSame('MXN', $aggregated[$caCampaign->id]['currency']);
        $this->assertSame('1460.88', $aggregated[$caCampaign->id]['spend']);
        $this->assertSame('2921.75', $aggregated[$caCampaign->id]['advertised_sales']);
        $this->assertSame('730.44', $aggregated[$caCampaign->id]['other_sales']);
        $this->assertSame('3652.19', $aggregated[$caCampaign->id]['sales']);
    }

    public function test_multiplier_calculator_bcmath_matrix_redline_and_bounds(): void
    {
        // 1.50 * 1.50 * 1.40 = 3.1500 (+110.00%)
        $calc = $this->multiplierCalculator->calculate(
            baseBid: '1.5000',
            placementMultipliers: [
                'search_ingrid' => 50,
                'buy_box' => 20,
            ],
            platformMultipliers: [
                'mobile' => 40,
                'desktop' => 10,
            ],
        );

        $this->assertSame('1.5000', $calc['base_bid']);
        $this->assertSame('3.1500', $calc['max_effective_bid']);
        $this->assertSame('110.00', $calc['increase_pct']);
        $this->assertSame('2.1000', $calc['multiplier_factor']);
        $this->assertFalse($calc['exceeds_warning']);
        $this->assertSame('search_ingrid', $calc['max_placement']);
        $this->assertSame('mobile', $calc['max_device']);

        // 5 x 3 matrix completeness
        $this->assertSame(
            ['search_ingrid', 'buy_box', 'item_page', 'home_page', 'search_carousel'],
            array_keys($calc['matrix']),
        );
        foreach ($calc['matrix'] as $deviceMap) {
            $this->assertSame(['desktop', 'mobile', 'app'], array_keys($deviceMap));
        }
        $this->assertSame('1.9800', $calc['matrix']['buy_box']['desktop']);
        $this->assertSame('1.5000', $calc['matrix']['home_page']['app']);

        // Exact 2.5x redline boundary triggers warning
        $exactRedline = $this->multiplierCalculator->calculate(
            baseBid: '1.0000',
            placementMultipliers: ['search_ingrid' => 150],
            platformMultipliers: [],
        );
        $this->assertSame('2.5000', $exactRedline['multiplier_factor']);
        $this->assertTrue($exactRedline['exceeds_warning']);

        // Above 2.5x redline triggers warning; custom threshold overrides
        $highRedline = $this->multiplierCalculator->calculate(
            baseBid: '1.0000',
            placementMultipliers: ['search_ingrid' => 120],
            platformMultipliers: ['mobile' => 80],
        );
        $this->assertSame('3.9600', $highRedline['max_effective_bid']);
        $this->assertSame('3.9600', $highRedline['multiplier_factor']);
        $this->assertTrue($highRedline['exceeds_warning']);

        $customThreshold = $this->multiplierCalculator->calculate(
            baseBid: '1.0000',
            placementMultipliers: ['search_ingrid' => 120],
            platformMultipliers: ['mobile' => 80],
            warnThreshold: '4.0',
        );
        $this->assertFalse($customThreshold['exceeds_warning']);

        // 0% and 900% bounds allowed
        $maxBound = $this->multiplierCalculator->calculate(
            baseBid: '0.5000',
            placementMultipliers: ['search_ingrid' => 900],
            platformMultipliers: ['desktop' => 0],
        );
        $this->assertSame('5.0000', $maxBound['max_effective_bid']);
        $this->assertSame('900.00', $maxBound['increase_pct']);

        // Negative multiplier rejected
        $negativeRejected = false;
        try {
            $this->multiplierCalculator->calculate('1.0000', ['search_ingrid' => -1]);
        } catch (InvalidArgumentException) {
            $negativeRejected = true;
        }
        $this->assertTrue($negativeRejected);

        // > 900% rejected
        $overMaxRejected = false;
        try {
            $this->multiplierCalculator->calculate('1.0000', [], ['mobile' => '900.0001']);
        } catch (InvalidArgumentException) {
            $overMaxRejected = true;
        }
        $this->assertTrue($overMaxRejected);

        // Unsupported key rejected
        $badKeyRejected = false;
        try {
            $this->multiplierCalculator->calculate('1.0000', ['unknown_slot' => 10]);
        } catch (InvalidArgumentException) {
            $badKeyRejected = true;
        }
        $this->assertTrue($badKeyRejected);
    }

    public function test_walmart_rule_validator_bids_budgets_and_dictionary_overrides(): void
    {
        // SP Auto $0.20
        $this->assertNotEmpty($this->ruleValidator->validateBid('sponsored_products', 'auto', '0.1999'));
        $this->assertSame([], $this->ruleValidator->validateBid('sponsored_products', 'auto', '0.2000'));

        // SP Manual $0.30
        $this->assertNotEmpty($this->ruleValidator->validateBid('sponsored_products', 'manual', '0.2999'));
        $this->assertSame([], $this->ruleValidator->validateBid('sponsored_products', 'manual', '0.3000'));

        // SB & SV $0.50
        $this->assertNotEmpty($this->ruleValidator->validateBid('sponsored_brands', 'manual', '0.4999'));
        $this->assertSame([], $this->ruleValidator->validateBid('sponsored_brands', 'manual', '0.5000'));
        $this->assertNotEmpty($this->ruleValidator->validateBid('sponsored_videos', 'manual', '0.4999'));
        $this->assertSame([], $this->ruleValidator->validateBid('sponsored_videos', 'manual', '0.5000'));

        // SP min daily $10.00, min total $50.00, total >= daily
        $this->assertNotEmpty($this->ruleValidator->validateCampaignBudgets('sponsored_products', '9.99', '50.00'));
        $this->assertNotEmpty($this->ruleValidator->validateCampaignBudgets('sponsored_products', '10.00', '49.99'));
        $this->assertNotEmpty($this->ruleValidator->validateCampaignBudgets('sponsored_products', '80.00', '70.00'));
        $this->assertSame([], $this->ruleValidator->validateCampaignBudgets('sponsored_products', '10.00', '50.00'));
        $this->assertSame([], $this->ruleValidator->validateCampaignBudgets('sponsored_products', '80.00', '80.00'));
        $this->assertSame([], $this->ruleValidator->validateCampaignBudgets('sponsored_products', '10.00', null));

        // SB/SV min daily $50.00, min total $100.00
        $this->assertNotEmpty($this->ruleValidator->validateCampaignBudgets('sponsored_brands', '49.99', '100.00'));
        $this->assertNotEmpty($this->ruleValidator->validateCampaignBudgets('sponsored_videos', '50.00', '99.99'));
        $this->assertSame([], $this->ruleValidator->validateCampaignBudgets('sponsored_brands', '50.00', '100.00'));
        $this->assertSame([], $this->ruleValidator->validateCampaignBudgets('sponsored_videos', '50.00', '100.00'));

        // Tenant-specific system_dictionaries override affects Acme only
        SystemDictionary::query()->create([
            'tenant_id' => $this->acme->id,
            'group_code' => 'walmart_thresholds',
            'item_key' => 'sp_manual_min_bid',
            'label_zh' => 'Acme SP 手动最低出价',
            'label_en' => '0.4500',
            'sort_order' => 10,
            'is_active' => true,
            'extra' => ['value' => '0.4500'],
        ]);

        SystemDictionary::query()->create([
            'tenant_id' => $this->acme->id,
            'group_code' => 'walmart_thresholds',
            'item_key' => 'sp_min_daily_budget',
            'label_zh' => 'Acme SP 最低日预算',
            'label_en' => '25.00',
            'sort_order' => 20,
            'is_active' => true,
            'extra' => ['value' => '25.00'],
        ]);

        $this->assertNotEmpty($this->ruleValidator->validateBid('sponsored_products', 'manual', '0.3500', $this->acme->id));
        $this->assertSame([], $this->ruleValidator->validateBid('sponsored_products', 'manual', '0.4500', $this->acme->id));
        $this->assertNotEmpty($this->ruleValidator->validateCampaignBudgets('sponsored_products', '15.00', '60.00', $this->acme->id));
        $this->assertSame([], $this->ruleValidator->validateCampaignBudgets('sponsored_products', '25.00', '60.00', $this->acme->id));

        // Nova remains on global dictionary defaults
        $this->assertSame([], $this->ruleValidator->validateBid('sponsored_products', 'manual', '0.3000', $this->nova->id));
        $this->assertSame([], $this->ruleValidator->validateCampaignBudgets('sponsored_products', '10.00', '50.00', $this->nova->id));
    }

    public function test_retail_readiness_evaluator_green_yellow_and_red_states(): void
    {
        // Green: in_stock + has_buy_box + rank <= 128 + category_match + quality thresholds met
        $green = $this->readinessEvaluator->evaluate([
            'stock_status' => 'in_stock',
            'has_buy_box' => true,
            'organic_rank' => 128,
            'category_match' => true,
            'rating' => '3.50',
            'review_count' => 10,
            'listing_score' => 80,
        ]);
        $this->assertSame('green', $green['level']);
        $this->assertTrue($green['retail_ready']);
        $this->assertTrue($green['search_ingrid_eligible']);
        $this->assertSame([], $green['warnings']);

        // Yellow: organic_rank > 128
        $yellowRank = $this->readinessEvaluator->evaluate([
            'stock_status' => 'in_stock',
            'has_buy_box' => true,
            'organic_rank' => 129,
            'category_match' => true,
            'rating' => '4.60',
            'review_count' => 120,
            'listing_score' => 92,
        ]);
        $this->assertSame('yellow', $yellowRank['level']);
        $this->assertFalse($yellowRank['retail_ready']);
        $this->assertFalse($yellowRank['search_ingrid_eligible']);
        $this->assertSame('ORGANIC_RANK_ABOVE_128', $yellowRank['checks'][1]['reason_code']);
        $this->assertCount(1, $yellowRank['warnings']);

        // Yellow: category_match = false
        $yellowCategory = $this->readinessEvaluator->evaluate([
            'stock_status' => 'in_stock',
            'has_buy_box' => true,
            'organic_rank' => 25,
            'category_match' => false,
            'rating' => '4.60',
            'review_count' => 120,
            'listing_score' => 92,
        ]);
        $this->assertSame('yellow', $yellowCategory['level']);
        $this->assertFalse($yellowCategory['retail_ready']);
        $this->assertFalse($yellowCategory['search_ingrid_eligible']);
        $this->assertSame('CATEGORY_MISMATCH', $yellowCategory['checks'][1]['reason_code']);

        // Yellow: low listing_score (< 80) while rank <= 128 & buy box ready
        $yellowScore = $this->readinessEvaluator->evaluate([
            'stock_status' => 'in_stock',
            'has_buy_box' => true,
            'organic_rank' => 40,
            'category_match' => true,
            'rating' => '4.20',
            'review_count' => 50,
            'listing_score' => 75,
        ]);
        $this->assertSame('yellow', $yellowScore['level']);
        $this->assertFalse($yellowScore['retail_ready']);
        $this->assertTrue($yellowScore['search_ingrid_eligible']);
        $this->assertSame('QUALITY_THRESHOLD_NOT_MET', $yellowScore['checks'][2]['reason_code']);

        // Red: out_of_stock even with top rank and quality
        $redStock = $this->readinessEvaluator->evaluate([
            'stock_status' => 'out_of_stock',
            'has_buy_box' => true,
            'organic_rank' => 5,
            'category_match' => true,
            'rating' => '4.90',
            'review_count' => 500,
            'listing_score' => 98,
        ]);
        $this->assertSame('red', $redStock['level']);
        $this->assertFalse($redStock['retail_ready']);
        $this->assertFalse($redStock['search_ingrid_eligible']);
        $this->assertSame('STOCK_NOT_IN_STOCK', $redStock['checks'][0]['reason_code']);

        // Red: has_buy_box = false
        $redBuyBox = $this->readinessEvaluator->evaluate([
            'stock_status' => 'in_stock',
            'has_buy_box' => false,
            'organic_rank' => 10,
            'category_match' => true,
            'rating' => '4.80',
            'review_count' => 300,
            'listing_score' => 95,
        ]);
        $this->assertSame('red', $redBuyBox['level']);
        $this->assertFalse($redBuyBox['retail_ready']);
        $this->assertFalse($redBuyBox['search_ingrid_eligible']);
        $this->assertSame('NO_BUY_BOX', $redBuyBox['checks'][0]['reason_code']);

        // Red: both out_of_stock and has_buy_box = false
        $redBoth = $this->readinessEvaluator->evaluate([
            'stock_status' => 'out_of_stock',
            'has_buy_box' => false,
            'organic_rank' => 10,
            'category_match' => true,
            'rating' => '4.80',
            'review_count' => 300,
            'listing_score' => 95,
        ]);
        $this->assertSame('red', $redBoth['level']);
        $this->assertSame('OUT_OF_STOCK_AND_NO_BUY_BOX', $redBoth['checks'][0]['reason_code']);
    }
}
