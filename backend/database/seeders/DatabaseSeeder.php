<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            AdPlatformSeeder::class,
            TenantAndOrganizationSeeder::class,
            ExchangeRateAndDictionarySeeder::class,
            AuditLogSeeder::class,
            WalmartConnectPhase2Seeder::class,
            Phase4AutomationSeeder::class,
            Phase5EnterpriseDssSeeder::class,
        ]);
    }
}
