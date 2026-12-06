<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AdPlatform;
use Illuminate\Database\Seeder;

class AdPlatformSeeder extends Seeder
{
    public function run(): void
    {
        AdPlatform::query()->updateOrCreate(
            ['code' => 'walmart_connect'],
            [
                'name' => 'Walmart Connect',
                'is_enabled' => true,
                'capabilities' => [
                    'campaign_types' => ['sponsored_products', 'sponsored_brands', 'sponsored_videos', 'dss'],
                    'seller_types' => ['3p_seller', '1p_supplier'],
                    'marketplaces' => ['US', 'CA', 'MX'],
                    'attribution_windows' => ['3d', '14d', '30d'],
                    'supports_placement_multipliers' => true,
                    'supports_device_multipliers' => true,
                    'supports_dayparting' => true,
                ],
                'adapter_class' => 'App\\Domain\\AdPlatform\\WalmartConnectMockAdapter',
            ],
        );

        AdPlatform::query()->updateOrCreate(
            ['code' => 'amazon_ads'],
            [
                'name' => 'Amazon Ads',
                'is_enabled' => false,
                'capabilities' => [
                    'campaign_types' => ['sponsored_products', 'sponsored_brands', 'sponsored_display'],
                    'seller_types' => ['3p_seller', '1p_vendor'],
                    'marketplaces' => ['US', 'CA', 'UK', 'DE'],
                    'attribution_windows' => ['7d', '14d', '30d'],
                    'status' => 'planned',
                ],
                'adapter_class' => null,
            ],
        );
    }
}
