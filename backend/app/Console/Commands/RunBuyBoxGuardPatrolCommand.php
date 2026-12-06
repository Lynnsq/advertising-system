<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Automation\BuyBoxGuardService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\Tenant;
use Illuminate\Console\Command;

class RunBuyBoxGuardPatrolCommand extends Command
{
    protected $signature = 'automation:buybox-patrol
                            {--tenant= : Tenant ID or code}
                            {--dry-run : Simulate without modifying ad items}';

    protected $description = 'Patrol catalog products for Buy Box loss or stockout and auto-pause or restore linked ad items.';

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        BuyBoxGuardService $buyBoxGuard,
    ): int {
        $tenantOpt = $this->option('tenant');
        $dryRun = (bool) $this->option('dry-run');

        $tenantsQuery = Tenant::query()->where('status', 'active')->orderBy('id');

        if (is_string($tenantOpt) && trim($tenantOpt) !== '') {
            $trimmed = trim($tenantOpt);
            if (ctype_digit($trimmed)) {
                $tenantsQuery->where('id', (int) $trimmed);
            } else {
                $tenantsQuery->where('code', $trimmed);
            }
        }

        $tenants = $tenantsQuery->get();
        if ($tenants->isEmpty()) {
            $this->warn('No matching active tenants found for Buy Box patrol.');

            return is_string($tenantOpt) && trim($tenantOpt) !== '' ? self::FAILURE : self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            $result = $tenantContext->runInTenant(
                (int) $tenant->id,
                static fn (): array => $dataScopeResolver->withoutAdDataScope(
                    static fn (): array => $buyBoxGuard->patrolForTenant(
                        tenantId: (int) $tenant->id,
                        actor: null,
                        storeId: null,
                        productIds: null,
                        dryRun: $dryRun,
                    ),
                ),
            );

            $this->info(sprintf(
                '[%s] checked=%d paused_items=%d restored_items=%d skipped_manual=%d dry_run=%s',
                $tenant->code,
                $result['checked_products'],
                $result['paused_ad_items'],
                $result['restored_ad_items'],
                $result['skipped_manual_items'],
                $dryRun ? 'true' : 'false',
            ));
        }

        return self::SUCCESS;
    }
}
