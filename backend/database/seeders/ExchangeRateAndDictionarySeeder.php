<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ExchangeRate;
use App\Models\SystemDictionary;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

class ExchangeRateAndDictionarySeeder extends Seeder
{
    public function run(): void
    {
        $effectiveDate = '2026-12-01';

        $globalRates = [
            ['from' => 'USD', 'to' => 'USD', 'rate' => '1.0000'],
            ['from' => 'USD', 'to' => 'CAD', 'rate' => '1.3850'],
            ['from' => 'USD', 'to' => 'MXN', 'rate' => '20.1500'],
            ['from' => 'CAD', 'to' => 'USD', 'rate' => '0.7220'],
            ['from' => 'MXN', 'to' => 'USD', 'rate' => '0.0496'],
        ];

        foreach ($globalRates as $rate) {
            ExchangeRate::query()->updateOrCreate(
                [
                    'tenant_id' => null,
                    'from_currency' => $rate['from'],
                    'to_currency' => $rate['to'],
                    'effective_date' => $effectiveDate,
                ],
                [
                    'rate' => $rate['rate'],
                ],
            );
        }

        $acme = Tenant::query()->where('code', 'acme_global')->first();
        if ($acme instanceof Tenant) {
            ExchangeRate::query()->updateOrCreate(
                [
                    'tenant_id' => $acme->id,
                    'from_currency' => 'CAD',
                    'to_currency' => 'USD',
                    'effective_date' => $effectiveDate,
                ],
                [
                    'rate' => '0.7250',
                ],
            );
        }

        $dictionaries = [
            // marketplace
            ['group_code' => 'marketplace', 'item_key' => 'US', 'label_zh' => '美国站 (US)', 'label_en' => 'United States (US)', 'sort_order' => 10, 'extra' => ['currency' => 'USD', 'timezone' => 'America/Los_Angeles']],
            ['group_code' => 'marketplace', 'item_key' => 'CA', 'label_zh' => '加拿大站 (CA)', 'label_en' => 'Canada (CA)', 'sort_order' => 20, 'extra' => ['currency' => 'CAD', 'timezone' => 'America/New_York']],
            ['group_code' => 'marketplace', 'item_key' => 'MX', 'label_zh' => '墨西哥站 (MX)', 'label_en' => 'Mexico (MX)', 'sort_order' => 30, 'extra' => ['currency' => 'MXN', 'timezone' => 'America/Los_Angeles']],

            // seller_type
            ['group_code' => 'seller_type', 'item_key' => '3p_seller', 'label_zh' => '3P 第三方卖家', 'label_en' => '3P Marketplace Seller', 'sort_order' => 10, 'extra' => null],
            ['group_code' => 'seller_type', 'item_key' => '1p_supplier', 'label_zh' => '1P 自营供应商', 'label_en' => '1P Supplier', 'sort_order' => 20, 'extra' => null],

            // currency
            ['group_code' => 'currency', 'item_key' => 'USD', 'label_zh' => '美元 (USD)', 'label_en' => 'US Dollar (USD)', 'sort_order' => 10, 'extra' => ['symbol' => '$']],
            ['group_code' => 'currency', 'item_key' => 'CAD', 'label_zh' => '加元 (CAD)', 'label_en' => 'Canadian Dollar (CAD)', 'sort_order' => 20, 'extra' => ['symbol' => 'CA$']],
            ['group_code' => 'currency', 'item_key' => 'MXN', 'label_zh' => '墨西哥比索 (MXN)', 'label_en' => 'Mexican Peso (MXN)', 'sort_order' => 30, 'extra' => ['symbol' => 'MX$']],

            // timezone
            ['group_code' => 'timezone', 'item_key' => 'America/Los_Angeles', 'label_zh' => '美西时间 (PST/PDT)', 'label_en' => 'Pacific Time (America/Los_Angeles)', 'sort_order' => 10, 'extra' => ['abbr' => 'PT']],
            ['group_code' => 'timezone', 'item_key' => 'America/New_York', 'label_zh' => '美东时间 (EST/EDT)', 'label_en' => 'Eastern Time (America/New_York)', 'sort_order' => 20, 'extra' => ['abbr' => 'ET']],
            ['group_code' => 'timezone', 'item_key' => 'Asia/Shanghai', 'label_zh' => '北京时间 (CST)', 'label_en' => 'China Standard Time (Asia/Shanghai)', 'sort_order' => 30, 'extra' => ['abbr' => 'CST']],
            ['group_code' => 'timezone', 'item_key' => 'UTC', 'label_zh' => '协调世界时 (UTC)', 'label_en' => 'Coordinated Universal Time (UTC)', 'sort_order' => 40, 'extra' => ['abbr' => 'UTC']],

            // walmart_thresholds
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sp_auto_min_bid', 'label_zh' => 'SP 自动最低出价', 'label_en' => 'SP Auto Minimum Bid', 'sort_order' => 10, 'extra' => ['value' => '0.2000', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sp_manual_min_bid', 'label_zh' => 'SP 手动最低出价', 'label_en' => 'SP Manual Minimum Bid', 'sort_order' => 20, 'extra' => ['value' => '0.3000', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sb_min_bid', 'label_zh' => 'SB 最低出价', 'label_en' => 'Sponsored Brands Minimum Bid', 'sort_order' => 30, 'extra' => ['value' => '0.5000', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sv_min_bid', 'label_zh' => 'SV 最低出价', 'label_en' => 'Sponsored Videos Minimum Bid', 'sort_order' => 40, 'extra' => ['value' => '0.5000', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sp_min_daily_budget', 'label_zh' => 'SP 最低日预算', 'label_en' => 'SP Minimum Daily Budget', 'sort_order' => 50, 'extra' => ['value' => '10.00', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sp_min_total_budget', 'label_zh' => 'SP 最低总预算', 'label_en' => 'SP Minimum Total Budget', 'sort_order' => 60, 'extra' => ['value' => '50.00', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sb_min_daily_budget', 'label_zh' => 'SB/SV 最低日预算', 'label_en' => 'SB/SV Minimum Daily Budget', 'sort_order' => 70, 'extra' => ['value' => '50.00', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'sb_min_total_budget', 'label_zh' => 'SB/SV 最低总预算', 'label_en' => 'SB/SV Minimum Total Budget', 'sort_order' => 80, 'extra' => ['value' => '100.00', 'unit' => 'USD']],
            ['group_code' => 'walmart_thresholds', 'item_key' => 'max_multiplier_pct', 'label_zh' => '最高竞价乘数百分比', 'label_en' => 'Maximum Multiplier Percentage', 'sort_order' => 90, 'extra' => ['value' => '900.0000', 'unit' => 'percent']],
        ];

        foreach ($dictionaries as $item) {
            SystemDictionary::query()->updateOrCreate(
                [
                    'tenant_id' => null,
                    'group_code' => $item['group_code'],
                    'item_key' => $item['item_key'],
                ],
                [
                    'label_zh' => $item['label_zh'],
                    'label_en' => $item['label_en'],
                    'sort_order' => $item['sort_order'],
                    'is_active' => true,
                    'extra' => $item['extra'],
                ],
            );
        }
    }
}
