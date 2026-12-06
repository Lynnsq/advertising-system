<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AdPlatform;
use App\Models\CatalogProduct;
use App\Models\Store;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class WalmartConnectPhase2Seeder extends Seeder
{
    private const START_DATE = '2026-09-08';

    private const DAYS = 90;

    private const SEARCH_TERM_DAYS = 20;

    private const SEED_TIMESTAMP = '2026-12-06 00:00:00';

    /**
     * @var list<string>
     */
    private const PLACEMENTS = [
        'search_ingrid',
        'buy_box',
        'item_page',
        'home_page',
        'search_carousel',
    ];

    /**
     * @var list<string>
     */
    private const DEVICES = [
        'desktop',
        'mobile',
        'app',
    ];

    /**
     * Deterministic weights summing to 1000 across 5 placements x 3 devices (15 cells).
     *
     * @var array<string, int>
     */
    private const PLACEMENT_DEVICE_WEIGHTS = [
        'search_ingrid|desktop' => 150,
        'search_ingrid|mobile' => 240,
        'search_ingrid|app' => 110,
        'buy_box|desktop' => 70,
        'buy_box|mobile' => 110,
        'buy_box|app' => 50,
        'item_page|desktop' => 45,
        'item_page|mobile' => 65,
        'item_page|app' => 30,
        'home_page|desktop' => 20,
        'home_page|mobile' => 30,
        'home_page|app' => 15,
        'search_carousel|desktop' => 20,
        'search_carousel|mobile' => 30,
        'search_carousel|app' => 15,
    ];

    public function run(): void
    {
        $tenantContext = app(TenantContext::class);
        $dataScopeResolver = app(DataScopeResolver::class);

        $tenantContext->runWithoutTenantScope(function () use ($dataScopeResolver): void {
            $dataScopeResolver->withoutAdDataScope(function (): void {
                $this->seedAll();
            });
        });
    }

    private function seedAll(): void
    {
        $walmart = AdPlatform::query()->where('code', 'walmart_connect')->firstOrFail();
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $stores = [
            'WM-US-3P-01' => Store::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('code', 'WM-US-3P-01')->firstOrFail(),
            'WM-US-1P-01' => Store::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('code', 'WM-US-1P-01')->firstOrFail(),
            'WM-CA-3P-01' => Store::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('code', 'WM-CA-3P-01')->firstOrFail(),
            'NOVA-US-3P-01' => Store::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('code', 'NOVA-US-3P-01')->firstOrFail(),
            'NOVA-MX-3P-01' => Store::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('code', 'NOVA-MX-3P-01')->firstOrFail(),
        ];

        $accounts = [
            'WM-ACC-1001' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1001')->firstOrFail(),
            'WM-ACC-1002' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1002')->firstOrFail(),
            'WM-ACC-1003' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1003')->firstOrFail(),
            'WM-ACC-1004' => AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1004')->firstOrFail(),
            'NOVA-ACC-2001' => AdAccount::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'NOVA-ACC-2001')->firstOrFail(),
            'NOVA-ACC-2002' => AdAccount::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'NOVA-ACC-2002')->firstOrFail(),
        ];

        $products = $this->seedCatalogProducts($stores);
        $campaigns = $this->seedCampaigns($walmart, $accounts);
        $adGroups = $this->seedAdGroups($campaigns);
        $adItems = $this->seedAdItems($adGroups, $products);
        $adKeywords = $this->seedAdKeywords($adGroups);
        $this->seedNegativeKeywords($campaigns, $adGroups);

        DB::transaction(function () use ($stores, $accounts, $campaigns, $adGroups, $adItems, $adKeywords): void {
            $this->seedDailyAndPlacementMetrics($stores, $accounts, $campaigns, $adGroups, $adItems, $adKeywords);
            $this->seedSearchTermMetrics($adGroups, $adKeywords);
            $this->seedEventAnnotations($accounts, $campaigns, $adGroups, $adItems, $adKeywords);
        });
    }

    /**
     * @param  array<string, Store>  $stores
     * @return array<string, CatalogProduct>
     */
    private function seedCatalogProducts(array $stores): array
    {
        $definitions = [
            // WM-US-3P-01 (6 products: Green, Yellow, Red mix)
            [
                'store' => 'WM-US-3P-01',
                'item_id' => 'WM-ITEM-1001',
                'sku' => 'ACME-HM-001',
                'title' => 'Acme Memory Foam Ergonomic Pillow 2-Pack',
                'brand' => 'Acme Home',
                'product_line' => 'Home & Living',
                'category_name' => 'Bedding & Pillows',
                'price' => '49.99',
                'inventory_qty' => 420,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '49.99',
                'organic_rank' => 18,
                'category_match' => true,
                'rating' => '4.70',
                'review_count' => 245,
                'listing_score' => 94,
                'retail_ready' => true,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-US-3P-01',
                'item_id' => 'WM-ITEM-1002',
                'sku' => 'ACME-HM-002',
                'title' => 'Acme Weighted Cooling Blanket Queen 15lb',
                'brand' => 'Acme Home',
                'product_line' => 'Home & Living',
                'category_name' => 'Bedding & Pillows',
                'price' => '79.99',
                'inventory_qty' => 185,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '79.99',
                'organic_rank' => 64,
                'category_match' => true,
                'rating' => '4.40',
                'review_count' => 112,
                'listing_score' => 88,
                'retail_ready' => true,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-US-3P-01',
                'item_id' => 'WM-ITEM-1003',
                'sku' => 'ACME-HM-003',
                'title' => 'Acme Linen Blackout Curtain Set 84-Inch',
                'brand' => 'Acme Home',
                'product_line' => 'Home & Living',
                'category_name' => 'Window Treatments',
                'price' => '54.99',
                'inventory_qty' => 96,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '54.99',
                'organic_rank' => 165,
                'category_match' => true,
                'rating' => '4.10',
                'review_count' => 48,
                'listing_score' => 84,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-US-3P-01',
                'item_id' => 'WM-ITEM-1004',
                'sku' => 'ACME-KT-001',
                'title' => 'Acme Stainless Air Fryer Toaster Oven 18L',
                'brand' => 'Acme Kitchen',
                'product_line' => 'Kitchen Appliances',
                'category_name' => 'Small Kitchen Appliances',
                'price' => '139.99',
                'inventory_qty' => 260,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '139.99',
                'organic_rank' => 32,
                'category_match' => true,
                'rating' => '4.80',
                'review_count' => 310,
                'listing_score' => 96,
                'retail_ready' => true,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-US-3P-01',
                'item_id' => 'WM-ITEM-1005',
                'sku' => 'ACME-KT-002',
                'title' => 'Acme Precision Gooseneck Electric Kettle',
                'brand' => 'Acme Kitchen',
                'product_line' => 'Kitchen Appliances',
                'category_name' => 'Home Decor',
                'price' => '64.50',
                'inventory_qty' => 75,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '64.50',
                'organic_rank' => 95,
                'category_match' => false,
                'rating' => '3.80',
                'review_count' => 22,
                'listing_score' => 68,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-US-3P-01',
                'item_id' => 'WM-ITEM-1006',
                'sku' => 'ACME-HM-004',
                'title' => 'Acme Ultrasonic Cool Mist Humidifier 4L',
                'brand' => 'Acme Home',
                'product_line' => 'Home & Living',
                'category_name' => 'Air Quality',
                'price' => '44.99',
                'inventory_qty' => 0,
                'stock_status' => 'out_of_stock',
                'has_buy_box' => false,
                'buy_box_price' => null,
                'organic_rank' => 112,
                'category_match' => true,
                'rating' => '4.30',
                'review_count' => 85,
                'listing_score' => 89,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],

            // WM-US-1P-01 (3 products)
            [
                'store' => 'WM-US-1P-01',
                'item_id' => 'WM-ITEM-2001',
                'sku' => 'ACME-PRO-001',
                'title' => 'Acme Pro 20V Brushless Cordless Drill Kit',
                'brand' => 'Acme Pro',
                'product_line' => 'Tools & Hardware',
                'category_name' => 'Power Tools',
                'price' => '159.00',
                'inventory_qty' => 540,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '159.00',
                'organic_rank' => 12,
                'category_match' => true,
                'rating' => '4.60',
                'review_count' => 180,
                'listing_score' => 92,
                'retail_ready' => true,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-US-1P-01',
                'item_id' => 'WM-ITEM-2002',
                'sku' => 'ACME-PRO-002',
                'title' => 'Acme Pro Laser Distance Measurer 165ft',
                'brand' => 'Acme Pro',
                'product_line' => 'Tools & Hardware',
                'category_name' => 'Measuring Tools',
                'price' => '69.99',
                'inventory_qty' => 110,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '69.99',
                'organic_rank' => 88,
                'category_match' => true,
                'rating' => '3.90',
                'review_count' => 7,
                'listing_score' => 72,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-US-1P-01',
                'item_id' => 'WM-ITEM-2003',
                'sku' => 'ACME-PRO-003',
                'title' => 'Acme Pro Heavy-Duty Torque Wrench Set',
                'brand' => 'Acme Pro',
                'product_line' => 'Tools & Hardware',
                'category_name' => 'Hand Tools',
                'price' => '129.99',
                'inventory_qty' => 38,
                'stock_status' => 'in_stock',
                'has_buy_box' => false,
                'buy_box_price' => '119.99',
                'organic_rank' => 54,
                'category_match' => true,
                'rating' => '4.20',
                'review_count' => 64,
                'listing_score' => 86,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],

            // WM-CA-3P-01 (2 products, CAD)
            [
                'store' => 'WM-CA-3P-01',
                'item_id' => 'WM-ITEM-3001',
                'sku' => 'ACME-CA-001',
                'title' => 'Acme All-Season Microfiber Duvet Insert CA',
                'brand' => 'Acme Home',
                'product_line' => 'Home & Living',
                'category_name' => 'Bedding & Pillows',
                'price' => '94.99',
                'inventory_qty' => 210,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '94.99',
                'organic_rank' => 27,
                'category_match' => true,
                'rating' => '4.50',
                'review_count' => 92,
                'listing_score' => 91,
                'retail_ready' => true,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'WM-CA-3P-01',
                'item_id' => 'WM-ITEM-3002',
                'sku' => 'ACME-CA-002',
                'title' => 'Acme Bamboo Bath Caddy Tray Organizer CA',
                'brand' => 'Acme Home',
                'product_line' => 'Home & Living',
                'category_name' => 'Kitchen Storage',
                'price' => '48.99',
                'inventory_qty' => 64,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '48.99',
                'organic_rank' => 184,
                'category_match' => false,
                'rating' => '4.00',
                'review_count' => 19,
                'listing_score' => 76,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],

            // NOVA-US-3P-01 (3 products, USD)
            [
                'store' => 'NOVA-US-3P-01',
                'item_id' => 'NOVA-ITEM-4001',
                'sku' => 'NOVA-PC-001',
                'title' => 'Nova Sonic Electric Toothbrush with 6 Heads',
                'brand' => 'Nova Essentials',
                'product_line' => 'Personal Care',
                'category_name' => 'Oral Care',
                'price' => '59.99',
                'inventory_qty' => 620,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '59.99',
                'organic_rank' => 19,
                'category_match' => true,
                'rating' => '4.75',
                'review_count' => 412,
                'listing_score' => 95,
                'retail_ready' => true,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'NOVA-US-3P-01',
                'item_id' => 'NOVA-ITEM-4002',
                'sku' => 'NOVA-PC-002',
                'title' => 'Nova Cordless Water Flosser Portable 300ml',
                'brand' => 'Nova Essentials',
                'product_line' => 'Personal Care',
                'category_name' => 'Oral Care',
                'price' => '42.99',
                'inventory_qty' => 140,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '42.99',
                'organic_rank' => 142,
                'category_match' => true,
                'rating' => '4.20',
                'review_count' => 35,
                'listing_score' => 83,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'NOVA-US-3P-01',
                'item_id' => 'NOVA-ITEM-4003',
                'sku' => 'NOVA-PC-003',
                'title' => 'Nova Ionic Salon Hair Dryer Diffuser Set',
                'brand' => 'Nova Essentials',
                'product_line' => 'Personal Care',
                'category_name' => 'Hair Care Appliances',
                'price' => '89.99',
                'inventory_qty' => 0,
                'stock_status' => 'out_of_stock',
                'has_buy_box' => false,
                'buy_box_price' => null,
                'organic_rank' => 210,
                'category_match' => true,
                'rating' => '3.40',
                'review_count' => 8,
                'listing_score' => 65,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],

            // NOVA-MX-3P-01 (2 products, MXN)
            [
                'store' => 'NOVA-MX-3P-01',
                'item_id' => 'NOVA-ITEM-5001',
                'sku' => 'NOVA-MX-001',
                'title' => 'Nova Cafetera Espresso Compacta 15 Bar MX',
                'brand' => 'Nova Home MX',
                'product_line' => 'Home & Kitchen',
                'category_name' => 'Cafeteras',
                'price' => '2499.00',
                'inventory_qty' => 190,
                'stock_status' => 'in_stock',
                'has_buy_box' => true,
                'buy_box_price' => '2499.00',
                'organic_rank' => 24,
                'category_match' => true,
                'rating' => '4.65',
                'review_count' => 156,
                'listing_score' => 90,
                'retail_ready' => true,
                'auto_pause_on_stockout' => true,
            ],
            [
                'store' => 'NOVA-MX-3P-01',
                'item_id' => 'NOVA-ITEM-5002',
                'sku' => 'NOVA-MX-002',
                'title' => 'Nova Licuadora Profesional Vidrio 1200W MX',
                'brand' => 'Nova Home MX',
                'product_line' => 'Home & Kitchen',
                'category_name' => 'Licuadoras',
                'price' => '1799.00',
                'inventory_qty' => 3,
                'stock_status' => 'low_stock',
                'has_buy_box' => false,
                'buy_box_price' => '1699.00',
                'organic_rank' => 79,
                'category_match' => true,
                'rating' => '4.10',
                'review_count' => 28,
                'listing_score' => 82,
                'retail_ready' => false,
                'auto_pause_on_stockout' => true,
            ],
        ];

        $result = [];

        foreach ($definitions as $def) {
            $store = $stores[$def['store']];

            /** @var CatalogProduct $product */
            $product = CatalogProduct::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $store->tenant_id,
                    'store_id' => $store->id,
                    'item_id' => $def['item_id'],
                ],
                [
                    'sku' => $def['sku'],
                    'title' => $def['title'],
                    'brand' => $def['brand'],
                    'product_line' => $def['product_line'],
                    'category_name' => $def['category_name'],
                    'image_url' => 'https://cdn.example.test/walmart/items/'.strtolower($def['item_id']).'.jpg',
                    'price' => $def['price'],
                    'inventory_qty' => $def['inventory_qty'],
                    'stock_status' => $def['stock_status'],
                    'has_buy_box' => $def['has_buy_box'],
                    'buy_box_price' => $def['buy_box_price'],
                    'organic_rank' => $def['organic_rank'],
                    'category_match' => $def['category_match'],
                    'rating' => $def['rating'],
                    'review_count' => $def['review_count'],
                    'listing_score' => $def['listing_score'],
                    'retail_ready' => $def['retail_ready'],
                    'auto_pause_on_stockout' => $def['auto_pause_on_stockout'],
                    'last_checked_at' => self::SEED_TIMESTAMP,
                ],
            );

            $result[$def['item_id']] = $product;
        }

        return $result;
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @return array<string, AdCampaign>
     */
    private function seedCampaigns(AdPlatform $platform, array $accounts): array
    {
        $definitions = [
            // WM-ACC-1001 (3 campaigns: SP Auto, SP Manual >2.5x redline, SB sync_state=failed)
            [
                'account' => 'WM-ACC-1001',
                'external_id' => 'CMP-ACME-1001',
                'name' => 'US Home Bedding - SP Auto Discovery',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'auto',
                'status' => 'enabled',
                'daily_budget' => '120.00',
                'total_budget' => '3500.00',
                'budget_rollover' => true,
                'start_date' => '2026-09-01',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 30, 'buy_box' => 20, 'item_page' => 10, 'home_page' => 0, 'search_carousel' => 15],
                'platform_multipliers' => ['desktop' => 10, 'mobile' => 25, 'app' => 15],
                'bidding_strategy' => 'dynamic_up_down',
            ],
            [
                'account' => 'WM-ACC-1001',
                'external_id' => 'CMP-ACME-1002',
                'name' => 'US Home Pillows & Blankets - SP Manual Exact',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'manual',
                'status' => 'enabled',
                'daily_budget' => '180.00',
                'total_budget' => '5000.00',
                'budget_rollover' => false,
                'start_date' => '2026-09-01',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                // Max effective multiplier = (1 + 1.20) * (1 + 0.80) = 3.96x (>2.5x redline)
                'placement_multipliers' => ['search_ingrid' => 120, 'buy_box' => 60, 'item_page' => 25, 'home_page' => 10, 'search_carousel' => 15],
                'platform_multipliers' => ['desktop' => 20, 'mobile' => 80, 'app' => 40],
                'bidding_strategy' => 'dynamic_up_down',
            ],
            [
                'account' => 'WM-ACC-1001',
                'external_id' => 'CMP-ACME-1003',
                'name' => 'US Acme Home Brand Showcase - SB',
                'campaign_type' => 'sponsored_brands',
                'targeting_type' => 'manual',
                'status' => 'enabled',
                'daily_budget' => '90.00',
                'total_budget' => '2400.00',
                'budget_rollover' => false,
                'start_date' => '2026-09-05',
                'end_date' => null,
                'sync_state' => 'failed',
                'sync_error' => 'Walmart Connect API 429 rate limit exceeded during budget sync',
                'placement_multipliers' => ['search_ingrid' => 40, 'buy_box' => 15, 'item_page' => 10, 'home_page' => 20, 'search_carousel' => 10],
                'platform_multipliers' => ['desktop' => 15, 'mobile' => 30, 'app' => 20],
                'bidding_strategy' => 'fixed',
            ],

            // WM-ACC-1002 (2 campaigns)
            [
                'account' => 'WM-ACC-1002',
                'external_id' => 'CMP-ACME-1004',
                'name' => 'US Kitchen Air Fryer - SP Manual Core',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'manual',
                'status' => 'enabled',
                'daily_budget' => '150.00',
                'total_budget' => '4200.00',
                'budget_rollover' => true,
                'start_date' => '2026-09-01',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 50, 'buy_box' => 30, 'item_page' => 15, 'home_page' => 5, 'search_carousel' => 20],
                'platform_multipliers' => ['desktop' => 10, 'mobile' => 40, 'app' => 25],
                'bidding_strategy' => 'dynamic_up_down',
            ],
            [
                'account' => 'WM-ACC-1002',
                'external_id' => 'CMP-ACME-1005',
                'name' => 'US Kitchen Appliances Demo - SV',
                'campaign_type' => 'sponsored_videos',
                'targeting_type' => 'manual',
                'status' => 'enabled',
                'daily_budget' => '110.00',
                'total_budget' => '3000.00',
                'budget_rollover' => false,
                'start_date' => '2026-09-10',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 25, 'buy_box' => 10, 'item_page' => 15, 'home_page' => 10, 'search_carousel' => 20],
                'platform_multipliers' => ['desktop' => 15, 'mobile' => 15, 'app' => 10],
                'bidding_strategy' => 'fixed',
            ],

            // WM-ACC-1003 (2 campaigns: 1P Supplier)
            [
                'account' => 'WM-ACC-1003',
                'external_id' => 'CMP-ACME-1006',
                'name' => 'US Pro 1P Power Tools - SP Auto',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'auto',
                'status' => 'enabled',
                'daily_budget' => '220.00',
                'total_budget' => '6500.00',
                'budget_rollover' => true,
                'start_date' => '2026-09-01',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 60, 'buy_box' => 35, 'item_page' => 20, 'home_page' => 5, 'search_carousel' => 15],
                'platform_multipliers' => ['desktop' => 25, 'mobile' => 45, 'app' => 20],
                'bidding_strategy' => 'dynamic_up_down',
            ],
            [
                'account' => 'WM-ACC-1003',
                'external_id' => 'CMP-ACME-1007',
                'name' => 'US Pro 1P Hardware Brand - SB',
                'campaign_type' => 'sponsored_brands',
                'targeting_type' => 'manual',
                'status' => 'paused',
                'daily_budget' => '80.00',
                'total_budget' => '1800.00',
                'budget_rollover' => false,
                'start_date' => '2026-09-01',
                'end_date' => '2026-12-31',
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 20, 'buy_box' => 10, 'item_page' => 5, 'home_page' => 10, 'search_carousel' => 5],
                'platform_multipliers' => ['desktop' => 10, 'mobile' => 10, 'app' => 5],
                'bidding_strategy' => 'fixed',
            ],

            // WM-ACC-1004 (2 campaigns: CA CAD)
            [
                'account' => 'WM-ACC-1004',
                'external_id' => 'CMP-ACME-1008',
                'name' => 'CA Home Bedding - SP Auto',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'auto',
                'status' => 'enabled',
                'daily_budget' => '95.00',
                'total_budget' => '2600.00',
                'budget_rollover' => false,
                'start_date' => '2026-09-01',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 35, 'buy_box' => 20, 'item_page' => 10, 'home_page' => 0, 'search_carousel' => 10],
                'platform_multipliers' => ['desktop' => 10, 'mobile' => 25, 'app' => 15],
                'bidding_strategy' => 'dynamic_up_down',
            ],
            [
                'account' => 'WM-ACC-1004',
                'external_id' => 'CMP-ACME-1009',
                'name' => 'CA Home Duvet Defense - SP Manual',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'manual',
                'status' => 'enabled',
                'daily_budget' => '130.00',
                'total_budget' => '3800.00',
                'budget_rollover' => true,
                'start_date' => '2026-09-03',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                // Max effective multiplier = 1.90 * 1.50 = 2.85x (>2.5x redline)
                'placement_multipliers' => ['search_ingrid' => 90, 'buy_box' => 45, 'item_page' => 20, 'home_page' => 5, 'search_carousel' => 15],
                'platform_multipliers' => ['desktop' => 15, 'mobile' => 50, 'app' => 25],
                'bidding_strategy' => 'dynamic_up_down',
            ],

            // NOVA-ACC-2001 (2 campaigns: US USD)
            [
                'account' => 'NOVA-ACC-2001',
                'external_id' => 'CMP-NOVA-2001',
                'name' => 'Nova US Oral Care - SP Manual Top Rank',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'manual',
                'status' => 'enabled',
                'daily_budget' => '160.00',
                'total_budget' => '4500.00',
                'budget_rollover' => true,
                'start_date' => '2026-09-01',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 45, 'buy_box' => 25, 'item_page' => 15, 'home_page' => 10, 'search_carousel' => 15],
                'platform_multipliers' => ['desktop' => 15, 'mobile' => 35, 'app' => 20],
                'bidding_strategy' => 'dynamic_up_down',
            ],
            [
                'account' => 'NOVA-ACC-2001',
                'external_id' => 'CMP-NOVA-2002',
                'name' => 'Nova US Sonic Toothbrush Video - SV',
                'campaign_type' => 'sponsored_videos',
                'targeting_type' => 'manual',
                'status' => 'enabled',
                'daily_budget' => '100.00',
                'total_budget' => '2800.00',
                'budget_rollover' => false,
                'start_date' => '2026-09-05',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 30, 'buy_box' => 10, 'item_page' => 10, 'home_page' => 15, 'search_carousel' => 20],
                'platform_multipliers' => ['desktop' => 10, 'mobile' => 20, 'app' => 25],
                'bidding_strategy' => 'fixed',
            ],

            // NOVA-ACC-2002 (1 campaign: MX MXN)
            [
                'account' => 'NOVA-ACC-2002',
                'external_id' => 'CMP-NOVA-2003',
                'name' => 'Nova MX Cafeteras & Hogar - SP Auto',
                'campaign_type' => 'sponsored_products',
                'targeting_type' => 'auto',
                'status' => 'enabled',
                'daily_budget' => '1800.00',
                'total_budget' => '50000.00',
                'budget_rollover' => true,
                'start_date' => '2026-09-01',
                'end_date' => null,
                'sync_state' => 'synced',
                'sync_error' => null,
                'placement_multipliers' => ['search_ingrid' => 40, 'buy_box' => 25, 'item_page' => 10, 'home_page' => 5, 'search_carousel' => 10],
                'platform_multipliers' => ['desktop' => 10, 'mobile' => 30, 'app' => 15],
                'bidding_strategy' => 'dynamic_up_down',
            ],
        ];

        $result = [];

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
                    'campaign_type' => $def['campaign_type'],
                    'targeting_type' => $def['targeting_type'],
                    'status' => $def['status'],
                    'daily_budget' => $def['daily_budget'],
                    'total_budget' => $def['total_budget'],
                    'budget_rollover' => $def['budget_rollover'],
                    'start_date' => $def['start_date'],
                    'end_date' => $def['end_date'],
                    'sync_state' => $def['sync_state'],
                    'sync_error' => $def['sync_error'],
                    'last_synced_at' => $def['sync_state'] === 'synced' ? self::SEED_TIMESTAMP : null,
                    'external_updated_at' => self::SEED_TIMESTAMP,
                    'extra_attributes' => [
                        'placement_multipliers' => $def['placement_multipliers'],
                        'platform_multipliers' => $def['platform_multipliers'],
                        'bidding_strategy' => $def['bidding_strategy'],
                        'dayparting_enabled' => false,
                    ],
                    'deleted_at' => null,
                ],
            );

            $result[$def['external_id']] = $campaign;
        }

        return $result;
    }

    /**
     * @param  array<string, AdCampaign>  $campaigns
     * @return array<string, AdGroup>
     */
    private function seedAdGroups(array $campaigns): array
    {
        $definitions = [
            ['campaign' => 'CMP-ACME-1001', 'external_id' => 'AG-ACME-1001A', 'name' => 'Bedding Auto - Pillows', 'status' => 'enabled', 'default_bid' => '0.7500'],
            ['campaign' => 'CMP-ACME-1001', 'external_id' => 'AG-ACME-1001B', 'name' => 'Bedding Auto - Blankets & Curtains', 'status' => 'enabled', 'default_bid' => '0.6800'],
            ['campaign' => 'CMP-ACME-1002', 'external_id' => 'AG-ACME-1002A', 'name' => 'Memory Foam Pillow Exact', 'status' => 'enabled', 'default_bid' => '1.1500'],
            ['campaign' => 'CMP-ACME-1002', 'external_id' => 'AG-ACME-1002B', 'name' => 'Cooling Blanket Phrase/Broad', 'status' => 'enabled', 'default_bid' => '0.9500'],
            ['campaign' => 'CMP-ACME-1003', 'external_id' => 'AG-ACME-1003A', 'name' => 'Acme Home Brand Headline', 'status' => 'enabled', 'default_bid' => '1.3500'],
            ['campaign' => 'CMP-ACME-1003', 'external_id' => 'AG-ACME-1003B', 'name' => 'Acme Home Humidifier Banner', 'status' => 'paused', 'default_bid' => '0.8500'],
            ['campaign' => 'CMP-ACME-1004', 'external_id' => 'AG-ACME-1004A', 'name' => 'Air Fryer Oven Exact Core', 'status' => 'enabled', 'default_bid' => '1.4500'],
            ['campaign' => 'CMP-ACME-1004', 'external_id' => 'AG-ACME-1004B', 'name' => 'Electric Kettle Discovery', 'status' => 'enabled', 'default_bid' => '0.9000'],
            ['campaign' => 'CMP-ACME-1005', 'external_id' => 'AG-ACME-1005A', 'name' => 'Air Fryer Video Carousel', 'status' => 'enabled', 'default_bid' => '1.6000'],
            ['campaign' => 'CMP-ACME-1006', 'external_id' => 'AG-ACME-1006A', 'name' => 'Power Tools Auto Core', 'status' => 'enabled', 'default_bid' => '1.1000'],
            ['campaign' => 'CMP-ACME-1006', 'external_id' => 'AG-ACME-1006B', 'name' => 'Measuring & Hand Tools Auto', 'status' => 'enabled', 'default_bid' => '0.8500'],
            ['campaign' => 'CMP-ACME-1007', 'external_id' => 'AG-ACME-1007A', 'name' => 'Acme Pro Brand Defense', 'status' => 'paused', 'default_bid' => '1.2500'],
            ['campaign' => 'CMP-ACME-1008', 'external_id' => 'AG-ACME-1008A', 'name' => 'CA Bedding Auto Core', 'status' => 'enabled', 'default_bid' => '0.9500'],
            ['campaign' => 'CMP-ACME-1009', 'external_id' => 'AG-ACME-1009A', 'name' => 'CA Duvet Exact Defense', 'status' => 'enabled', 'default_bid' => '1.3000'],
            ['campaign' => 'CMP-NOVA-2001', 'external_id' => 'AG-NOVA-2001A', 'name' => 'Sonic Toothbrush Exact', 'status' => 'enabled', 'default_bid' => '1.2000'],
            ['campaign' => 'CMP-NOVA-2001', 'external_id' => 'AG-NOVA-2001B', 'name' => 'Water Flosser & Hair Dryer', 'status' => 'enabled', 'default_bid' => '0.9500'],
            ['campaign' => 'CMP-NOVA-2002', 'external_id' => 'AG-NOVA-2002A', 'name' => 'Oral Care Video Showcase', 'status' => 'enabled', 'default_bid' => '1.5000'],
            ['campaign' => 'CMP-NOVA-2003', 'external_id' => 'AG-NOVA-2003A', 'name' => 'Cafeteras y Licuadoras Auto MX', 'status' => 'enabled', 'default_bid' => '14.5000'],
        ];

        $result = [];

        foreach ($definitions as $def) {
            $campaign = $campaigns[$def['campaign']];

            /** @var AdGroup $group */
            $group = AdGroup::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'ad_account_id' => $campaign->ad_account_id,
                    'external_id' => $def['external_id'],
                ],
                [
                    'tenant_id' => $campaign->tenant_id,
                    'campaign_id' => $campaign->id,
                    'name' => $def['name'],
                    'status' => $def['status'],
                    'default_bid' => $def['default_bid'],
                    'sync_state' => 'synced',
                    'sync_error' => null,
                    'extra_attributes' => ['bid_strategy' => 'default'],
                    'deleted_at' => null,
                ],
            );

            $result[$def['external_id']] = $group;
        }

        return $result;
    }

    /**
     * @param  array<string, AdGroup>  $adGroups
     * @param  array<string, CatalogProduct>  $products
     * @return array<string, AdItem>
     */
    private function seedAdItems(array $adGroups, array $products): array
    {
        $definitions = [
            ['group' => 'AG-ACME-1001A', 'product' => 'WM-ITEM-1001', 'external_id' => 'ITEM-ACME-01', 'bid' => '0.7800', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1001A', 'product' => 'WM-ITEM-1002', 'external_id' => 'ITEM-ACME-02', 'bid' => '0.7200', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1001B', 'product' => 'WM-ITEM-1003', 'external_id' => 'ITEM-ACME-03', 'bid' => '0.6200', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1001B', 'product' => 'WM-ITEM-1006', 'external_id' => 'ITEM-ACME-04', 'bid' => '0.6500', 'status' => 'paused', 'paused_by_guard' => true],
            ['group' => 'AG-ACME-1002A', 'product' => 'WM-ITEM-1001', 'external_id' => 'ITEM-ACME-05', 'bid' => '1.1500', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1002B', 'product' => 'WM-ITEM-1002', 'external_id' => 'ITEM-ACME-06', 'bid' => '0.9800', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1002B', 'product' => 'WM-ITEM-1003', 'external_id' => 'ITEM-ACME-07', 'bid' => '0.8200', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1003A', 'product' => 'WM-ITEM-1001', 'external_id' => 'ITEM-ACME-08', 'bid' => '1.3500', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1003B', 'product' => 'WM-ITEM-1006', 'external_id' => 'ITEM-ACME-09', 'bid' => '0.8500', 'status' => 'paused', 'paused_by_guard' => true],
            ['group' => 'AG-ACME-1004A', 'product' => 'WM-ITEM-1004', 'external_id' => 'ITEM-ACME-10', 'bid' => '1.4500', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1004B', 'product' => 'WM-ITEM-1005', 'external_id' => 'ITEM-ACME-11', 'bid' => '0.8800', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1005A', 'product' => 'WM-ITEM-1004', 'external_id' => 'ITEM-ACME-12', 'bid' => '1.6000', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1006A', 'product' => 'WM-ITEM-2001', 'external_id' => 'ITEM-ACME-13', 'bid' => '1.1500', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1006B', 'product' => 'WM-ITEM-2002', 'external_id' => 'ITEM-ACME-14', 'bid' => '0.8200', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1006B', 'product' => 'WM-ITEM-2003', 'external_id' => 'ITEM-ACME-15', 'bid' => '0.9000', 'status' => 'paused', 'paused_by_guard' => true],
            ['group' => 'AG-ACME-1007A', 'product' => 'WM-ITEM-2001', 'external_id' => 'ITEM-ACME-16', 'bid' => '1.2500', 'status' => 'paused', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1008A', 'product' => 'WM-ITEM-3001', 'external_id' => 'ITEM-ACME-17', 'bid' => '0.9800', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1008A', 'product' => 'WM-ITEM-3002', 'external_id' => 'ITEM-ACME-18', 'bid' => '0.8400', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-ACME-1009A', 'product' => 'WM-ITEM-3001', 'external_id' => 'ITEM-ACME-19', 'bid' => '1.3000', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-NOVA-2001A', 'product' => 'NOVA-ITEM-4001', 'external_id' => 'ITEM-NOVA-20', 'bid' => '1.2200', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-NOVA-2001B', 'product' => 'NOVA-ITEM-4002', 'external_id' => 'ITEM-NOVA-21', 'bid' => '0.9200', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-NOVA-2001B', 'product' => 'NOVA-ITEM-4003', 'external_id' => 'ITEM-NOVA-22', 'bid' => '0.8800', 'status' => 'paused', 'paused_by_guard' => true],
            ['group' => 'AG-NOVA-2002A', 'product' => 'NOVA-ITEM-4001', 'external_id' => 'ITEM-NOVA-23', 'bid' => '1.5200', 'status' => 'enabled', 'paused_by_guard' => false],
            ['group' => 'AG-NOVA-2003A', 'product' => 'NOVA-ITEM-5001', 'external_id' => 'ITEM-NOVA-24', 'bid' => '15.2000', 'status' => 'enabled', 'paused_by_guard' => false],
        ];

        $result = [];

        foreach ($definitions as $def) {
            $group = $adGroups[$def['group']];
            $product = $products[$def['product']];

            /** @var AdItem $item */
            $item = AdItem::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'ad_account_id' => $group->ad_account_id,
                    'external_id' => $def['external_id'],
                ],
                [
                    'tenant_id' => $group->tenant_id,
                    'campaign_id' => $group->campaign_id,
                    'ad_group_id' => $group->id,
                    'catalog_product_id' => $product->id,
                    'item_id' => $product->item_id,
                    'sku' => $product->sku,
                    'title' => $product->title,
                    'bid' => $def['bid'],
                    'status' => $def['status'],
                    'paused_by_guard' => $def['paused_by_guard'],
                    'sync_state' => 'synced',
                    'sync_error' => null,
                    'extra_attributes' => [
                        'retail_ready' => $product->retail_ready,
                        'organic_rank' => $product->organic_rank,
                    ],
                    'deleted_at' => null,
                ],
            );

            $result[$def['external_id']] = $item;
        }

        return $result;
    }

    /**
     * @param  array<string, AdGroup>  $adGroups
     * @return array<string, AdKeyword>
     */
    private function seedAdKeywords(array $adGroups): array
    {
        $definitions = [
            // CMP-ACME-1002 (6 keywords under WM-ACC-1001)
            ['group' => 'AG-ACME-1002A', 'external_id' => 'KW-ACME-01', 'text' => 'memory foam pillow', 'match_type' => 'exact', 'bid' => '1.3500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1002A', 'external_id' => 'KW-ACME-02', 'text' => 'ergonomic neck pillow', 'match_type' => 'exact', 'bid' => '1.2500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1002A', 'external_id' => 'KW-ACME-03', 'text' => 'cooling bed pillow 2 pack', 'match_type' => 'phrase', 'bid' => '1.0500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1002B', 'external_id' => 'KW-ACME-04', 'text' => 'weighted cooling blanket', 'match_type' => 'exact', 'bid' => '1.4200', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1002B', 'external_id' => 'KW-ACME-05', 'text' => 'queen weighted blanket', 'match_type' => 'phrase', 'bid' => '1.1200', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1002B', 'external_id' => 'KW-ACME-06', 'text' => 'blackout linen curtains', 'match_type' => 'broad', 'bid' => '0.7800', 'status' => 'paused'],

            // CMP-ACME-1003 (4 keywords under WM-ACC-1001 SB)
            ['group' => 'AG-ACME-1003A', 'external_id' => 'KW-ACME-07', 'text' => 'acme home bedding', 'match_type' => 'exact', 'bid' => '1.5500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1003A', 'external_id' => 'KW-ACME-08', 'text' => 'luxury sleep pillows', 'match_type' => 'phrase', 'bid' => '1.2800', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1003A', 'external_id' => 'KW-ACME-09', 'text' => 'bedroom cooling comfort', 'match_type' => 'broad', 'bid' => '0.9200', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1003B', 'external_id' => 'KW-ACME-10', 'text' => 'cool mist humidifier', 'match_type' => 'exact', 'bid' => '0.8800', 'status' => 'paused'],

            // CMP-ACME-1004 (5 keywords under WM-ACC-1002)
            ['group' => 'AG-ACME-1004A', 'external_id' => 'KW-ACME-11', 'text' => 'air fryer toaster oven', 'match_type' => 'exact', 'bid' => '1.8500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1004A', 'external_id' => 'KW-ACME-12', 'text' => 'stainless convection oven', 'match_type' => 'phrase', 'bid' => '1.4800', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1004A', 'external_id' => 'KW-ACME-13', 'text' => 'countertop air fryer', 'match_type' => 'broad', 'bid' => '1.1500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1004B', 'external_id' => 'KW-ACME-14', 'text' => 'gooseneck electric kettle', 'match_type' => 'exact', 'bid' => '1.1000', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1004B', 'external_id' => 'KW-ACME-15', 'text' => 'pour over tea kettle', 'match_type' => 'phrase', 'bid' => '0.8600', 'status' => 'enabled'],

            // CMP-ACME-1005 (3 keywords under WM-ACC-1002 SV)
            ['group' => 'AG-ACME-1005A', 'external_id' => 'KW-ACME-16', 'text' => 'best air fryer oven', 'match_type' => 'exact', 'bid' => '1.9200', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1005A', 'external_id' => 'KW-ACME-17', 'text' => 'toaster oven air fryer combo', 'match_type' => 'phrase', 'bid' => '1.6400', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1005A', 'external_id' => 'KW-ACME-18', 'text' => 'kitchen air fryer appliance', 'match_type' => 'broad', 'bid' => '1.3500', 'status' => 'enabled'],

            // CMP-ACME-1007 (2 keywords under WM-ACC-1003 SB)
            ['group' => 'AG-ACME-1007A', 'external_id' => 'KW-ACME-19', 'text' => '20v brushless drill', 'match_type' => 'exact', 'bid' => '1.5000', 'status' => 'paused'],
            ['group' => 'AG-ACME-1007A', 'external_id' => 'KW-ACME-20', 'text' => 'cordless power drill kit', 'match_type' => 'phrase', 'bid' => '1.2200', 'status' => 'paused'],

            // CMP-ACME-1009 (3 keywords under WM-ACC-1004 CA)
            ['group' => 'AG-ACME-1009A', 'external_id' => 'KW-ACME-21', 'text' => 'microfiber duvet insert queen', 'match_type' => 'exact', 'bid' => '1.5500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1009A', 'external_id' => 'KW-ACME-22', 'text' => 'all season comforter ca', 'match_type' => 'phrase', 'bid' => '1.2500', 'status' => 'enabled'],
            ['group' => 'AG-ACME-1009A', 'external_id' => 'KW-ACME-23', 'text' => 'hotel duvet bedding', 'match_type' => 'broad', 'bid' => '0.9600', 'status' => 'enabled'],

            // CMP-NOVA-2001 (5 keywords under NOVA-ACC-2001)
            ['group' => 'AG-NOVA-2001A', 'external_id' => 'KW-NOVA-24', 'text' => 'sonic electric toothbrush', 'match_type' => 'exact', 'bid' => '1.4800', 'status' => 'enabled'],
            ['group' => 'AG-NOVA-2001A', 'external_id' => 'KW-NOVA-25', 'text' => 'rechargeable toothbrush heads', 'match_type' => 'phrase', 'bid' => '1.1800', 'status' => 'enabled'],
            ['group' => 'AG-NOVA-2001A', 'external_id' => 'KW-NOVA-26', 'text' => 'whitening sonic toothbrush', 'match_type' => 'broad', 'bid' => '0.9400', 'status' => 'enabled'],
            ['group' => 'AG-NOVA-2001B', 'external_id' => 'KW-NOVA-27', 'text' => 'cordless water flosser', 'match_type' => 'exact', 'bid' => '1.2600', 'status' => 'enabled'],
            ['group' => 'AG-NOVA-2001B', 'external_id' => 'KW-NOVA-28', 'text' => 'portable oral irrigator', 'match_type' => 'phrase', 'bid' => '0.9800', 'status' => 'enabled'],

            // CMP-NOVA-2002 (2 keywords under NOVA-ACC-2001 SV)
            ['group' => 'AG-NOVA-2002A', 'external_id' => 'KW-NOVA-29', 'text' => 'electric toothbrush review', 'match_type' => 'exact', 'bid' => '1.7500', 'status' => 'enabled'],
            ['group' => 'AG-NOVA-2002A', 'external_id' => 'KW-NOVA-30', 'text' => 'sonic dental care kit', 'match_type' => 'phrase', 'bid' => '1.4500', 'status' => 'enabled'],
        ];

        $result = [];

        foreach ($definitions as $def) {
            $group = $adGroups[$def['group']];

            /** @var AdKeyword $keyword */
            $keyword = AdKeyword::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'ad_account_id' => $group->ad_account_id,
                    'external_id' => $def['external_id'],
                ],
                [
                    'tenant_id' => $group->tenant_id,
                    'campaign_id' => $group->campaign_id,
                    'ad_group_id' => $group->id,
                    'keyword_text' => $def['text'],
                    'match_type' => $def['match_type'],
                    'bid' => $def['bid'],
                    'status' => $def['status'],
                    'sync_state' => 'synced',
                    'sync_error' => null,
                    'extra_attributes' => ['quality_tier' => 'core'],
                    'deleted_at' => null,
                ],
            );

            $result[$def['external_id']] = $keyword;
        }

        return $result;
    }

    /**
     * @param  array<string, AdCampaign>  $campaigns
     * @param  array<string, AdGroup>  $adGroups
     */
    private function seedNegativeKeywords(array $campaigns, array $adGroups): void
    {
        $definitions = [
            // Campaign-level and AdGroup-level negative keywords
            ['campaign' => 'CMP-ACME-1001', 'group' => null, 'external_id' => 'NKW-ACME-01', 'text' => 'cheap clearance pillow', 'match_type' => 'negative_phrase'],
            ['campaign' => 'CMP-ACME-1001', 'group' => 'AG-ACME-1001A', 'external_id' => 'NKW-ACME-02', 'text' => 'throw pillow cover only', 'match_type' => 'negative_exact'],
            ['campaign' => 'CMP-ACME-1002', 'group' => null, 'external_id' => 'NKW-ACME-03', 'text' => 'used pillow', 'match_type' => 'negative_phrase'],
            ['campaign' => 'CMP-ACME-1002', 'group' => 'AG-ACME-1002B', 'external_id' => 'NKW-ACME-04', 'text' => 'kids twin weighted blanket', 'match_type' => 'negative_exact'],
            ['campaign' => 'CMP-ACME-1004', 'group' => null, 'external_id' => 'NKW-ACME-05', 'text' => 'replacement parts only', 'match_type' => 'negative_phrase'],
            ['campaign' => 'CMP-ACME-1004', 'group' => 'AG-ACME-1004A', 'external_id' => 'NKW-ACME-06', 'text' => 'mini microwave oven', 'match_type' => 'negative_exact'],
            ['campaign' => 'CMP-ACME-1006', 'group' => null, 'external_id' => 'NKW-ACME-07', 'text' => 'battery charger only', 'match_type' => 'negative_phrase'],
            ['campaign' => 'CMP-ACME-1008', 'group' => 'AG-ACME-1008A', 'external_id' => 'NKW-ACME-08', 'text' => 'crib duvet cover', 'match_type' => 'negative_exact'],
            ['campaign' => 'CMP-ACME-1009', 'group' => null, 'external_id' => 'NKW-ACME-09', 'text' => 'feather down pillow', 'match_type' => 'negative_phrase'],
            ['campaign' => 'CMP-NOVA-2001', 'group' => null, 'external_id' => 'NKW-NOVA-10', 'text' => 'manual kids toothbrush', 'match_type' => 'negative_phrase'],
            ['campaign' => 'CMP-NOVA-2001', 'group' => 'AG-NOVA-2001B', 'external_id' => 'NKW-NOVA-11', 'text' => 'dental floss string', 'match_type' => 'negative_exact'],
            ['campaign' => 'CMP-NOVA-2003', 'group' => null, 'external_id' => 'NKW-NOVA-12', 'text' => 'cafetera usada repuesto', 'match_type' => 'negative_phrase'],
        ];

        foreach ($definitions as $def) {
            $campaign = $campaigns[$def['campaign']];
            $group = $def['group'] !== null ? $adGroups[$def['group']] : null;

            AdNegativeKeyword::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                [
                    'ad_account_id' => $campaign->ad_account_id,
                    'external_id' => $def['external_id'],
                ],
                [
                    'tenant_id' => $campaign->tenant_id,
                    'campaign_id' => $campaign->id,
                    'ad_group_id' => $group?->id,
                    'keyword_text' => $def['text'],
                    'match_type' => $def['match_type'],
                    'status' => 'enabled',
                    'sync_state' => 'synced',
                    'sync_error' => null,
                    'deleted_at' => null,
                ],
            );
        }
    }

    /**
     * @param  array<string, Store>  $stores
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $campaigns
     * @param  array<string, AdGroup>  $adGroups
     * @param  array<string, AdItem>  $adItems
     * @param  array<string, AdKeyword>  $adKeywords
     */
    private function seedDailyAndPlacementMetrics(
        array $stores,
        array $accounts,
        array $campaigns,
        array $adGroups,
        array $adItems,
        array $adKeywords,
    ): void {
        $startDate = CarbonImmutable::parse(self::START_DATE, 'UTC');

        $campaignsByAccount = [];
        foreach ($campaigns as $campaign) {
            $campaignsByAccount[(int) $campaign->ad_account_id][] = $campaign;
        }

        $groupsByCampaign = [];
        foreach ($adGroups as $group) {
            $groupsByCampaign[(int) $group->campaign_id][] = $group;
        }

        $itemsByGroup = [];
        foreach ($adItems as $item) {
            $itemsByGroup[(int) $item->ad_group_id][] = $item;
        }

        $keywordsByGroup = [];
        foreach ($adKeywords as $keyword) {
            $keywordsByGroup[(int) $keyword->ad_group_id][] = $keyword;
        }

        $accountsByStore = [];
        foreach ($accounts as $account) {
            $accountsByStore[(int) $account->store_id][] = $account;
        }

        $dailyRows = [];
        $placementRows = [];
        $storeSalesRows = [];

        for ($day = 0; $day < self::DAYS; $day++) {
            $metricDate = $startDate->addDays($day)->format('Y-m-d');
            $dayFactor = $this->daySeasonalityFactor($day);

            /** @var array<int, array<string, int>> $accountAggregates */
            $accountAggregates = [];

            foreach ($accounts as $account) {
                $accountId = (int) $account->id;
                $currencyFactor = $this->currencyScale($account->currency);
                $accountTotal = $this->emptyMetricBucket();

                foreach ($campaignsByAccount[$accountId] ?? [] as $campaign) {
                    $campaignId = (int) $campaign->id;
                    $campaignTotal = $this->emptyMetricBucket();

                    foreach ($groupsByCampaign[$campaignId] ?? [] as $group) {
                        $groupId = (int) $group->id;
                        $groupTotal = $this->emptyMetricBucket();

                        foreach ($itemsByGroup[$groupId] ?? [] as $item) {
                            $itemMetric = $this->generateLeafMetric(
                                seed: "item|{$item->external_id}|{$day}",
                                baseImpressions: $item->status === 'paused' ? 180 : 1450,
                                dayFactor: $dayFactor,
                                currencyScale: $currencyFactor,
                                roasTargetBasisPoints: 340,
                            );

                            $dailyRows[] = $this->buildDailyMetricRow(
                                tenantId: (int) $account->tenant_id,
                                platformId: (int) $account->platform_id,
                                accountId: $accountId,
                                metricDate: $metricDate,
                                entityType: 'item',
                                entityId: (int) $item->id,
                                currency: $account->currency,
                                m: $itemMetric,
                            );

                            $this->addBucket($groupTotal, $itemMetric);
                        }

                        foreach ($keywordsByGroup[$groupId] ?? [] as $keyword) {
                            $kwMetric = $this->generateLeafMetric(
                                seed: "kw|{$keyword->external_id}|{$day}",
                                baseImpressions: $keyword->status === 'paused' ? 140 : 980,
                                dayFactor: $dayFactor,
                                currencyScale: $currencyFactor,
                                roasTargetBasisPoints: $keyword->match_type === 'exact' ? 390 : ($keyword->match_type === 'phrase' ? 320 : 250),
                            );

                            $dailyRows[] = $this->buildDailyMetricRow(
                                tenantId: (int) $account->tenant_id,
                                platformId: (int) $account->platform_id,
                                accountId: $accountId,
                                metricDate: $metricDate,
                                entityType: 'keyword',
                                entityId: (int) $keyword->id,
                                currency: $account->currency,
                                m: $kwMetric,
                            );

                            $this->addBucket($groupTotal, $kwMetric);
                        }

                        $dailyRows[] = $this->buildDailyMetricRow(
                            tenantId: (int) $account->tenant_id,
                            platformId: (int) $account->platform_id,
                            accountId: $accountId,
                            metricDate: $metricDate,
                            entityType: 'ad_group',
                            entityId: $groupId,
                            currency: $account->currency,
                            m: $groupTotal,
                        );

                        $this->addBucket($campaignTotal, $groupTotal);
                    }

                    $dailyRows[] = $this->buildDailyMetricRow(
                        tenantId: (int) $account->tenant_id,
                        platformId: (int) $account->platform_id,
                        accountId: $accountId,
                        metricDate: $metricDate,
                        entityType: 'campaign',
                        entityId: $campaignId,
                        currency: $account->currency,
                        m: $campaignTotal,
                    );

                    foreach ($this->splitCampaignIntoPlacements($campaign, $account->currency, $metricDate, $campaignTotal) as $placementRow) {
                        $placementRows[] = $placementRow;
                    }

                    $this->addBucket($accountTotal, $campaignTotal);
                }

                $dailyRows[] = $this->buildDailyMetricRow(
                    tenantId: (int) $account->tenant_id,
                    platformId: (int) $account->platform_id,
                    accountId: $accountId,
                    metricDate: $metricDate,
                    entityType: 'account',
                    entityId: $accountId,
                    currency: $account->currency,
                    m: $accountTotal,
                );

                $accountAggregates[$accountId] = $accountTotal;
            }

            foreach ($stores as $store) {
                $storeId = (int) $store->id;
                $adSales14dCents = 0;
                $adOrders14d = 0;

                foreach ($accountsByStore[$storeId] ?? [] as $acc) {
                    $agg = $accountAggregates[(int) $acc->id] ?? $this->emptyMetricBucket();
                    $adSales14dCents += $agg['adv_sales_14d'] + $agg['other_sales_14d'];
                    $adOrders14d += $agg['orders_14d'];
                }

                $organicMultiplier = 180 + ($this->deterministicHashInt("store|{$store->code}|{$day}") % 70);
                $organicSalesCents = intdiv($adSales14dCents * $organicMultiplier, 100);
                $totalSalesCents = $adSales14dCents + $organicSalesCents;
                $organicOrders = max(1, intdiv($adOrders14d * $organicMultiplier, 100));
                $totalOrders = $adOrders14d + $organicOrders;

                $storeSalesRows[] = [
                    'tenant_id' => (int) $store->tenant_id,
                    'store_id' => $storeId,
                    'metric_date' => $metricDate,
                    'currency' => $store->currency,
                    'total_sales' => $this->formatCents($totalSalesCents),
                    'total_orders' => $totalOrders,
                    'organic_sales' => $this->formatCents($organicSalesCents),
                    'created_at' => self::SEED_TIMESTAMP,
                    'updated_at' => self::SEED_TIMESTAMP,
                ];
            }
        }

        foreach (array_chunk($storeSalesRows, 1000) as $chunk) {
            DB::table('store_daily_sales')->upsert(
                $chunk,
                ['store_id', 'metric_date'],
                ['tenant_id', 'currency', 'total_sales', 'total_orders', 'organic_sales', 'updated_at'],
            );
        }

        foreach (array_chunk($dailyRows, 1000) as $chunk) {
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

        foreach (array_chunk($placementRows, 1000) as $chunk) {
            DB::table('ad_placement_daily_metrics')->upsert(
                $chunk,
                ['account_id', 'campaign_id', 'metric_date', 'placement_type', 'device_type'],
                [
                    'tenant_id',
                    'currency',
                    'impressions',
                    'clicks',
                    'spend',
                    'advertised_sales_3d',
                    'other_sales_3d',
                    'sales_3d',
                    'orders_3d',
                    'advertised_sales_14d',
                    'other_sales_14d',
                    'sales_14d',
                    'orders_14d',
                    'advertised_sales_30d',
                    'other_sales_30d',
                    'sales_30d',
                    'orders_30d',
                    'updated_at',
                ],
            );
        }
    }

    /**
     * @param  array<string, AdGroup>  $adGroups
     * @param  array<string, AdKeyword>  $adKeywords
     */
    private function seedSearchTermMetrics(array $adGroups, array $adKeywords): void
    {
        $definitions = [
            // WM-ACC-1001 Auto & Manual (10 terms across none/harvested/negated)
            ['group' => 'AG-ACME-1001A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'ergonomic pillow side sleeper', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-ACME-1001A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'memory foam neck support pillow', 'status' => 'harvested', 'perf' => 'high'],
            ['group' => 'AG-ACME-1001A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'cheap hotel pillow bulk', 'status' => 'none', 'perf' => 'waste'],
            ['group' => 'AG-ACME-1001A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'throw pillow cover decorative', 'status' => 'negated', 'perf' => 'waste'],
            ['group' => 'AG-ACME-1001B', 'source_type' => 'auto', 'keyword' => null, 'term' => 'cooling weighted blanket 15 lb', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-ACME-1001B', 'source_type' => 'auto', 'keyword' => null, 'term' => 'linen blackout curtains 84', 'status' => 'none', 'perf' => 'medium'],
            ['group' => 'AG-ACME-1002A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-01', 'term' => 'memory foam bed pillow 2 pack', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-ACME-1002A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-03', 'term' => 'cooling bed pillow queen', 'status' => 'harvested', 'perf' => 'high'],
            ['group' => 'AG-ACME-1002B', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-05', 'term' => 'heavy blanket for hot sleepers', 'status' => 'none', 'perf' => 'medium'],
            ['group' => 'AG-ACME-1002B', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-05', 'term' => 'kids twin weighted blanket', 'status' => 'negated', 'perf' => 'waste'],

            // WM-ACC-1002 (6 terms)
            ['group' => 'AG-ACME-1004A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-13', 'term' => 'countertop air fryer 18l', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-ACME-1004A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-12', 'term' => 'stainless convection toaster oven', 'status' => 'harvested', 'perf' => 'high'],
            ['group' => 'AG-ACME-1004A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-13', 'term' => 'mini microwave oven dorm', 'status' => 'negated', 'perf' => 'waste'],
            ['group' => 'AG-ACME-1004B', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-15', 'term' => 'electric coffee kettle temperature control', 'status' => 'none', 'perf' => 'medium'],
            ['group' => 'AG-ACME-1004B', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-15', 'term' => 'whistling stovetop tea kettle', 'status' => 'none', 'perf' => 'waste'],
            ['group' => 'AG-ACME-1005A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-18', 'term' => 'family size air fryer oven', 'status' => 'none', 'perf' => 'high'],

            // WM-ACC-1003 (4 terms)
            ['group' => 'AG-ACME-1006A', 'source_type' => 'auto', 'keyword' => null, 'term' => '20v cordless brushless drill', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-ACME-1006A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'drill battery charger replacement', 'status' => 'negated', 'perf' => 'waste'],
            ['group' => 'AG-ACME-1006B', 'source_type' => 'auto', 'keyword' => null, 'term' => 'digital laser tape measure', 'status' => 'none', 'perf' => 'medium'],
            ['group' => 'AG-ACME-1006B', 'source_type' => 'auto', 'keyword' => null, 'term' => 'socket wrench metric 1/2 inch', 'status' => 'none', 'perf' => 'waste'],

            // WM-ACC-1004 CA (4 terms)
            ['group' => 'AG-ACME-1008A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'queen microfiber duvet insert', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-ACME-1008A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'crib duvet comforter', 'status' => 'negated', 'perf' => 'waste'],
            ['group' => 'AG-ACME-1009A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-23', 'term' => 'luxury hotel duvet canada', 'status' => 'harvested', 'perf' => 'high'],
            ['group' => 'AG-ACME-1009A', 'source_type' => 'keyword', 'keyword' => 'KW-ACME-22', 'term' => 'lightweight summer comforter queen', 'status' => 'none', 'perf' => 'medium'],

            // NOVA-ACC-2001 & NOVA-ACC-2002 (6 terms)
            ['group' => 'AG-NOVA-2001A', 'source_type' => 'keyword', 'keyword' => 'KW-NOVA-26', 'term' => 'sonic toothbrush replacement brush', 'status' => 'harvested', 'perf' => 'high'],
            ['group' => 'AG-NOVA-2001A', 'source_type' => 'keyword', 'keyword' => 'KW-NOVA-25', 'term' => 'electric toothbrush sensitive gums', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-NOVA-2001B', 'source_type' => 'keyword', 'keyword' => 'KW-NOVA-28', 'term' => 'cordless dental water pick', 'status' => 'none', 'perf' => 'medium'],
            ['group' => 'AG-NOVA-2001B', 'source_type' => 'keyword', 'keyword' => 'KW-NOVA-28', 'term' => 'manual waxed dental floss', 'status' => 'none', 'perf' => 'waste'],
            ['group' => 'AG-NOVA-2003A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'cafetera espresso 15 bar', 'status' => 'none', 'perf' => 'high'],
            ['group' => 'AG-NOVA-2003A', 'source_type' => 'auto', 'keyword' => null, 'term' => 'licuadora vaso de vidrio 1200w', 'status' => 'none', 'perf' => 'medium'],
        ];

        $endDate = CarbonImmutable::parse(self::START_DATE, 'UTC')->addDays(self::DAYS - 1);
        $firstTermDate = $endDate->subDays(self::SEARCH_TERM_DAYS - 1);
        $accountCurrencies = AdAccount::withoutGlobalScopes()->pluck('currency', 'id')->all();

        $rows = [];

        for ($dayOffset = 0; $dayOffset < self::SEARCH_TERM_DAYS; $dayOffset++) {
            $metricDate = $firstTermDate->addDays($dayOffset)->format('Y-m-d');

            foreach ($definitions as $def) {
                $group = $adGroups[$def['group']];
                $currency = (string) ($accountCurrencies[(int) $group->ad_account_id] ?? 'USD');
                $scale = $this->currencyScale($currency);
                $keyword = $def['keyword'] !== null ? $adKeywords[$def['keyword']] : null;

                $h = $this->deterministicHashInt("st|{$def['group']}|{$def['term']}|{$dayOffset}");
                $impressions = 160 + ($h % 420);
                $clicks = max(2, min($impressions, 5 + ($h % 22)));

                $cpcCents = intdiv((75 + ($h % 65)) * $scale, 100);
                $spendCents = $clicks * $cpcCents;

                if ($def['perf'] === 'waste') {
                    $orders3d = 0;
                    $orders14d = 0;
                    $orders30d = 0;
                    $sales3dCents = 0;
                    $sales14dCents = 0;
                    $sales30dCents = 0;
                } else {
                    $roasBp = $def['perf'] === 'high' ? 420 : 210;
                    $orders3d = max(1, intdiv($clicks, 7));
                    $orders14d = $orders3d + (($h % 3) === 0 ? 1 : 0);
                    $orders30d = $orders14d + (($h % 5) === 0 ? 1 : 0);
                    $sales14dCents = intdiv($spendCents * $roasBp, 100);
                    $sales3dCents = intdiv($sales14dCents * 75, 100);
                    $sales30dCents = $sales14dCents + intdiv($sales14dCents * 18, 100);
                }

                $rows[] = [
                    'tenant_id' => (int) $group->tenant_id,
                    'account_id' => (int) $group->ad_account_id,
                    'campaign_id' => (int) $group->campaign_id,
                    'ad_group_id' => (int) $group->id,
                    'metric_date' => $metricDate,
                    'search_term' => $def['term'],
                    'source_type' => $def['source_type'],
                    'source_keyword_id' => $keyword?->id,
                    'currency' => $currency,
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'spend' => $this->formatCents($spendCents),
                    'sales_3d' => $this->formatCents($sales3dCents),
                    'orders_3d' => $orders3d,
                    'sales_14d' => $this->formatCents($sales14dCents),
                    'orders_14d' => $orders14d,
                    'sales_30d' => $this->formatCents($sales30dCents),
                    'orders_30d' => $orders30d,
                    'harvested_status' => $def['status'],
                    'created_at' => self::SEED_TIMESTAMP,
                    'updated_at' => self::SEED_TIMESTAMP,
                ];
            }
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('ad_search_term_metrics')->upsert(
                $chunk,
                ['account_id', 'ad_group_id', 'metric_date', 'search_term', 'source_type'],
                [
                    'tenant_id',
                    'campaign_id',
                    'source_keyword_id',
                    'currency',
                    'impressions',
                    'clicks',
                    'spend',
                    'sales_3d',
                    'orders_3d',
                    'sales_14d',
                    'orders_14d',
                    'sales_30d',
                    'orders_30d',
                    'harvested_status',
                    'updated_at',
                ],
            );
        }
    }

    /**
     * @param  array<string, AdAccount>  $accounts
     * @param  array<string, AdCampaign>  $campaigns
     * @param  array<string, AdGroup>  $adGroups
     * @param  array<string, AdItem>  $adItems
     * @param  array<string, AdKeyword>  $adKeywords
     */
    private function seedEventAnnotations(
        array $accounts,
        array $campaigns,
        array $adGroups,
        array $adItems,
        array $adKeywords,
    ): void {
        $definitions = [
            // 6 for WM-ACC-1001
            ['key' => 'seed-anno-01', 'account' => 'WM-ACC-1001', 'entity_type' => 'keyword', 'entity_id' => $adKeywords['KW-ACME-01']->id, 'date' => '2026-09-18', 'type' => 'manual_bid_change', 'title' => 'Raised bid on memory foam pillow ($1.15 -> $1.35)', 'actor' => 'Acme 3P Operator', 'detail' => ['before' => '1.1500', 'after' => '1.3500']],
            ['key' => 'seed-anno-02', 'account' => 'WM-ACC-1001', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1002']->id, 'date' => '2026-10-05', 'type' => 'budget_change', 'title' => 'Increased SP Manual daily budget ($140 -> $180)', 'actor' => 'Acme 3P Operator', 'detail' => ['before' => '140.00', 'after' => '180.00']],
            ['key' => 'seed-anno-03', 'account' => 'WM-ACC-1001', 'entity_type' => 'item', 'entity_id' => $adItems['ITEM-ACME-04']->id, 'date' => '2026-10-22', 'type' => 'stockout', 'title' => 'Humidifier 4L out of stock; auto-paused item', 'actor' => 'BuyBox Guard', 'detail' => ['sku' => 'ACME-HM-004', 'inventory_qty' => 0]],
            ['key' => 'seed-anno-04', 'account' => 'WM-ACC-1001', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1001']->id, 'date' => '2026-11-11', 'type' => 'rule_executed', 'title' => 'Auto-harvested high-ROAS search term from SP Auto', 'actor' => 'Automation Rule Engine', 'detail' => ['search_term' => 'memory foam neck support pillow']],
            ['key' => 'seed-anno-05', 'account' => 'WM-ACC-1001', 'entity_type' => 'item', 'entity_id' => $adItems['ITEM-ACME-01']->id, 'date' => '2026-11-24', 'type' => 'listing_price_change', 'title' => 'Cyber week promotional price adjustment ($54.99 -> $49.99)', 'actor' => 'Acme Tenant Admin', 'detail' => ['before' => '54.99', 'after' => '49.99']],
            ['key' => 'seed-anno-06', 'account' => 'WM-ACC-1001', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1003']->id, 'date' => '2026-12-04', 'type' => 'external_sync', 'title' => 'SB budget sync failed with upstream 429 rate limit', 'actor' => 'Walmart Connect Adapter', 'detail' => ['sync_state' => 'failed']],

            // 4 for WM-ACC-1002
            ['key' => 'seed-anno-07', 'account' => 'WM-ACC-1002', 'entity_type' => 'keyword', 'entity_id' => $adKeywords['KW-ACME-11']->id, 'date' => '2026-09-24', 'type' => 'manual_bid_change', 'title' => 'Boosted Air Fryer core bid for Q4 ramp ($1.55 -> $1.85)', 'actor' => 'Acme Tenant Admin', 'detail' => ['before' => '1.5500', 'after' => '1.8500']],
            ['key' => 'seed-anno-08', 'account' => 'WM-ACC-1002', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1004']->id, 'date' => '2026-10-16', 'type' => 'budget_change', 'title' => 'Added budget rollover and $150/day cap', 'actor' => 'Acme Tenant Admin', 'detail' => ['daily_budget' => '150.00']],
            ['key' => 'seed-anno-09', 'account' => 'WM-ACC-1002', 'entity_type' => 'ad_group', 'entity_id' => $adGroups['AG-ACME-1004A']->id, 'date' => '2026-11-18', 'type' => 'rule_executed', 'title' => 'Negated non-converting microwave search term', 'actor' => 'Automation Rule Engine', 'detail' => ['term' => 'mini microwave oven dorm']],
            ['key' => 'seed-anno-10', 'account' => 'WM-ACC-1002', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1005']->id, 'date' => '2026-11-29', 'type' => 'external_sync', 'title' => 'Sponsored Videos creative & bid sync verified', 'actor' => 'Walmart Connect Adapter', 'detail' => ['status' => 'synced']],

            // 4 for WM-ACC-1003
            ['key' => 'seed-anno-11', 'account' => 'WM-ACC-1003', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1006']->id, 'date' => '2026-09-14', 'type' => 'budget_change', 'title' => '1P Power Tools daily budget raised ($180 -> $220)', 'actor' => 'Acme Tenant Admin', 'detail' => ['before' => '180.00', 'after' => '220.00']],
            ['key' => 'seed-anno-12', 'account' => 'WM-ACC-1003', 'entity_type' => 'item', 'entity_id' => $adItems['ITEM-ACME-15']->id, 'date' => '2026-10-11', 'type' => 'lost_buy_box', 'title' => 'Torque Wrench Set lost Buy Box ($129.99 vs $119.99)', 'actor' => 'BuyBox Guard', 'detail' => ['sku' => 'ACME-PRO-003', 'buy_box_price' => '119.99']],
            ['key' => 'seed-anno-13', 'account' => 'WM-ACC-1003', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1007']->id, 'date' => '2026-11-08', 'type' => 'rule_executed', 'title' => 'Paused 1P Brand SB campaign on ROAS guardrail', 'actor' => 'Automation Rule Engine', 'detail' => ['status' => 'paused']],
            ['key' => 'seed-anno-14', 'account' => 'WM-ACC-1003', 'entity_type' => 'item', 'entity_id' => $adItems['ITEM-ACME-13']->id, 'date' => '2026-11-27', 'type' => 'listing_price_change', 'title' => 'Black Friday price update on 20V Drill Kit ($179 -> $159)', 'actor' => 'Acme Tenant Admin', 'detail' => ['before' => '179.00', 'after' => '159.00']],

            // 3 for WM-ACC-1004 (CA)
            ['key' => 'seed-anno-15', 'account' => 'WM-ACC-1004', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1009']->id, 'date' => '2026-09-29', 'type' => 'manual_bid_change', 'title' => 'Adjusted CA Search In-grid multiplier to +90%', 'actor' => 'Acme Tenant Admin', 'detail' => ['search_ingrid' => 90]],
            ['key' => 'seed-anno-16', 'account' => 'WM-ACC-1004', 'entity_type' => 'keyword', 'entity_id' => $adKeywords['KW-ACME-21']->id, 'date' => '2026-10-27', 'type' => 'manual_bid_change', 'title' => 'Raised CA Duvet Exact bid (CA$1.35 -> CA$1.55)', 'actor' => 'Acme Tenant Admin', 'detail' => ['before' => '1.3500', 'after' => '1.5500']],
            ['key' => 'seed-anno-17', 'account' => 'WM-ACC-1004', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-ACME-1008']->id, 'date' => '2026-12-01', 'type' => 'external_sync', 'title' => 'Monthly CA account reconciliation completed', 'actor' => 'Walmart Connect Adapter', 'detail' => ['marketplace' => 'CA']],

            // 4 for NOVA-ACC-2001 (Nova US)
            ['key' => 'seed-anno-18', 'account' => 'NOVA-ACC-2001', 'entity_type' => 'keyword', 'entity_id' => $adKeywords['KW-NOVA-24']->id, 'date' => '2026-09-21', 'type' => 'manual_bid_change', 'title' => 'Increased Sonic Toothbrush bid ($1.25 -> $1.48)', 'actor' => 'Nova Tenant Admin', 'detail' => ['before' => '1.2500', 'after' => '1.4800']],
            ['key' => 'seed-anno-19', 'account' => 'NOVA-ACC-2001', 'entity_type' => 'item', 'entity_id' => $adItems['ITEM-NOVA-22']->id, 'date' => '2026-10-19', 'type' => 'stockout', 'title' => 'Nova Hair Dryer stockout triggered pause guard', 'actor' => 'BuyBox Guard', 'detail' => ['sku' => 'NOVA-PC-003']],
            ['key' => 'seed-anno-20', 'account' => 'NOVA-ACC-2001', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-NOVA-2001']->id, 'date' => '2026-11-15', 'type' => 'budget_change', 'title' => 'Pre-Black-Friday budget bump ($120 -> $160)', 'actor' => 'Nova Tenant Admin', 'detail' => ['before' => '120.00', 'after' => '160.00']],
            ['key' => 'seed-anno-21', 'account' => 'NOVA-ACC-2001', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-NOVA-2002']->id, 'date' => '2026-11-28', 'type' => 'rule_executed', 'title' => 'Scaled SV video daily budget by +15% on ROAS > 3.5', 'actor' => 'Automation Rule Engine', 'detail' => ['roas' => '3.75']],

            // 3 for NOVA-ACC-2002 (Nova MX)
            ['key' => 'seed-anno-22', 'account' => 'NOVA-ACC-2002', 'entity_type' => 'campaign', 'entity_id' => $campaigns['CMP-NOVA-2003']->id, 'date' => '2026-10-03', 'type' => 'budget_change', 'title' => 'Presupuesto diario MX ajustado (MX$1,400 -> MX$1,800)', 'actor' => 'Nova Tenant Admin', 'detail' => ['before' => '1400.00', 'after' => '1800.00']],
            ['key' => 'seed-anno-23', 'account' => 'NOVA-ACC-2002', 'entity_type' => 'account', 'entity_id' => $accounts['NOVA-ACC-2002']->id, 'date' => '2026-11-14', 'type' => 'listing_price_change', 'title' => 'Buen Fin promo price on Cafetera Espresso', 'actor' => 'Nova Tenant Admin', 'detail' => ['sku' => 'NOVA-MX-001']],
            ['key' => 'seed-anno-24', 'account' => 'NOVA-ACC-2002', 'entity_type' => 'account', 'entity_id' => $accounts['NOVA-ACC-2002']->id, 'date' => '2026-12-03', 'type' => 'lost_buy_box', 'title' => 'Low stock Buy Box alert on Licuadora Profesional MX', 'actor' => 'BuyBox Guard', 'detail' => ['sku' => 'NOVA-MX-002', 'inventory_qty' => 3]],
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
                'event_at' => $def['date'].' 14:30:00',
                'event_type' => $def['type'],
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
     * @return array<string, int>
     */
    private function generateLeafMetric(
        string $seed,
        int $baseImpressions,
        int $dayFactor,
        int $currencyScale,
        int $roasTargetBasisPoints,
    ): array {
        $h = $this->deterministicHashInt($seed);
        $variance = 80 + ($h % 45);
        $impressions = max(50, intdiv($baseImpressions * $dayFactor * $variance, 10000));
        $ctrBp = 110 + (($h >> 5) % 140); // 1.10% .. 2.49%
        $clicks = max(1, min($impressions, intdiv($impressions * $ctrBp, 10000)));
        $cpcCents = intdiv((68 + (($h >> 9) % 72)) * $currencyScale, 100);
        $spendCents = $clicks * $cpcCents;

        $roasVar = $roasTargetBasisPoints + (($h >> 12) % 90) - 45;
        $sales14dCents = max($spendCents, intdiv($spendCents * $roasVar, 100));
        $advShare14d = 68 + (($h >> 16) % 15); // 68% .. 82% direct advertised sales
        $adv14dCents = intdiv($sales14dCents * $advShare14d, 100);
        $other14dCents = $sales14dCents - $adv14dCents;

        $adv3dCents = intdiv($adv14dCents * (72 + (($h >> 20) % 12)), 100);
        $other3dCents = intdiv($other14dCents * (65 + (($h >> 22) % 15)), 100);

        $adv30dCents = $adv14dCents + intdiv($adv14dCents * (8 + (($h >> 24) % 10)), 100);
        $other30dCents = $other14dCents + intdiv($other14dCents * (12 + (($h >> 26) % 12)), 100);

        $orders14d = max(1, intdiv($clicks * (8 + (($h >> 14) % 7)), 100));
        $orders3d = max(0, min($orders14d, intdiv($orders14d * 75, 100)));
        $orders30d = $orders14d + (($h % 4) === 0 ? 1 : 0);

        $units3d = $orders3d + ($orders3d > 0 ? (($h >> 3) % 2) : 0);
        $units14d = max($units3d, $orders14d + (($h >> 4) % 2));
        $units30d = max($units14d, $orders30d + (($h >> 6) % 3));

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

    /**
     * @param  array<string, int>  $campaignTotal
     * @return list<array<string, mixed>>
     */
    private function splitCampaignIntoPlacements(
        AdCampaign $campaign,
        string $currency,
        string $metricDate,
        array $campaignTotal,
    ): array {
        $accountId = (int) $campaign->ad_account_id;
        $tenantId = (int) $campaign->tenant_id;
        $campaignId = (int) $campaign->id;

        $impressionsSplit = $this->distributeInt($campaignTotal['impressions']);
        $clicksSplit = $this->distributeInt($campaignTotal['clicks']);
        $spendSplit = $this->distributeInt($campaignTotal['spend']);

        $adv3dSplit = $this->distributeInt($campaignTotal['adv_sales_3d']);
        $advDelta14dSplit = $this->distributeInt(max(0, $campaignTotal['adv_sales_14d'] - $campaignTotal['adv_sales_3d']));
        $advDelta30dSplit = $this->distributeInt(max(0, $campaignTotal['adv_sales_30d'] - $campaignTotal['adv_sales_14d']));

        $other3dSplit = $this->distributeInt($campaignTotal['other_sales_3d']);
        $otherDelta14dSplit = $this->distributeInt(max(0, $campaignTotal['other_sales_14d'] - $campaignTotal['other_sales_3d']));
        $otherDelta30dSplit = $this->distributeInt(max(0, $campaignTotal['other_sales_30d'] - $campaignTotal['other_sales_14d']));

        $orders3dSplit = $this->distributeInt($campaignTotal['orders_3d']);
        $ordersDelta14dSplit = $this->distributeInt(max(0, $campaignTotal['orders_14d'] - $campaignTotal['orders_3d']));
        $ordersDelta30dSplit = $this->distributeInt(max(0, $campaignTotal['orders_30d'] - $campaignTotal['orders_14d']));

        $rows = [];
        foreach (self::PLACEMENTS as $placement) {
            foreach (self::DEVICES as $device) {
                $key = "{$placement}|{$device}";

                $adv3 = $adv3dSplit[$key];
                $adv14 = $adv3 + $advDelta14dSplit[$key];
                $adv30 = $adv14 + $advDelta30dSplit[$key];

                $other3 = $other3dSplit[$key];
                $other14 = $other3 + $otherDelta14dSplit[$key];
                $other30 = $other14 + $otherDelta30dSplit[$key];

                $ord3 = $orders3dSplit[$key];
                $ord14 = $ord3 + $ordersDelta14dSplit[$key];
                $ord30 = $ord14 + $ordersDelta30dSplit[$key];

                $rows[] = [
                    'tenant_id' => $tenantId,
                    'account_id' => $accountId,
                    'campaign_id' => $campaignId,
                    'metric_date' => $metricDate,
                    'placement_type' => $placement,
                    'device_type' => $device,
                    'currency' => $currency,
                    'impressions' => $impressionsSplit[$key],
                    'clicks' => $clicksSplit[$key],
                    'spend' => $this->formatCents($spendSplit[$key]),
                    'advertised_sales_3d' => $this->formatCents($adv3),
                    'other_sales_3d' => $this->formatCents($other3),
                    'sales_3d' => $this->formatCents($adv3 + $other3),
                    'orders_3d' => $ord3,
                    'advertised_sales_14d' => $this->formatCents($adv14),
                    'other_sales_14d' => $this->formatCents($other14),
                    'sales_14d' => $this->formatCents($adv14 + $other14),
                    'orders_14d' => $ord14,
                    'advertised_sales_30d' => $this->formatCents($adv30),
                    'other_sales_30d' => $this->formatCents($other30),
                    'sales_30d' => $this->formatCents($adv30 + $other30),
                    'orders_30d' => $ord30,
                    'created_at' => self::SEED_TIMESTAMP,
                    'updated_at' => self::SEED_TIMESTAMP,
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array<string, int>
     */
    private function distributeInt(int $total): array
    {
        $parts = [];
        $allocated = 0;

        foreach (self::PLACEMENT_DEVICE_WEIGHTS as $key => $weight) {
            $share = intdiv($total * $weight, 1000);
            $parts[$key] = $share;
            $allocated += $share;
        }

        $parts['search_ingrid|mobile'] += ($total - $allocated);

        return $parts;
    }

    private function daySeasonalityFactor(int $dayIndex): int
    {
        // Ramp toward Q4 + Black Friday / Cyber Week surge around days 76-84 (Nov 23 - Dec 1)
        $base = 92 + intdiv($dayIndex, 4);
        $weekdayBump = (($dayIndex % 7) >= 4) ? 12 : 0;
        $bfcmBoost = ($dayIndex >= 76 && $dayIndex <= 85) ? 38 : 0;

        return $base + $weekdayBump + $bfcmBoost;
    }

    private function currencyScale(string $currency): int
    {
        return match ($currency) {
            'CAD' => 138,
            'MXN' => 2015,
            default => 100,
        };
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
