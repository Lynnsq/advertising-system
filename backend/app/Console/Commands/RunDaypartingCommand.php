<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Automation\DaypartingService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\DaypartingSchedule;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

class RunDaypartingCommand extends Command
{
    protected $signature = 'automation:run-dayparting {--tenant= : Tenant ID or code} {--dry-run : Simulate without mutating campaigns, ad groups, or keywords}';

    protected $description = 'Apply enabled dayparting schedules for active tenants';

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        DaypartingService $daypartingService,
    ): int {
        $tenants = $this->resolveTenants($this->option('tenant'));
        if ($tenants === null) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $appliedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        foreach ($tenants as $tenant) {
            $tenantContext->runInTenant((int) $tenant->id, function () use (
                $tenant,
                $dataScopeResolver,
                $daypartingService,
                $dryRun,
                &$appliedCount,
                &$skippedCount,
                &$failedCount,
            ): void {
                /** @var Collection<int, DaypartingSchedule> $schedules */
                $schedules = $dataScopeResolver->withoutAdDataScope(
                    static fn (): Collection => DaypartingSchedule::query()
                        ->where('tenant_id', (int) $tenant->id)
                        ->where('is_enabled', true)
                        ->orderBy('id')
                        ->get(),
                );

                foreach ($schedules as $schedule) {
                    try {
                        $result = $daypartingService->applySchedule(
                            schedule: $schedule,
                            dryRun: $dryRun,
                        );

                        if (($result['skipped'] ?? false) === true) {
                            $skippedCount++;
                        } else {
                            $appliedCount++;
                        }
                    } catch (Throwable $e) {
                        $failedCount++;
                        $this->error(sprintf(
                            '[tenant:%s] Failed applying dayparting schedule #%d: %s',
                            $tenant->code,
                            (int) $schedule->id,
                            $e->getMessage(),
                        ));
                    }
                }
            });
        }

        $this->info(sprintf(
            'Dayparting finished (dry_run=%s): tenants=%d, applied=%d, skipped=%d, failed=%d.',
            $dryRun ? 'true' : 'false',
            $tenants->count(),
            $appliedCount,
            $skippedCount,
            $failedCount,
        ));

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return Collection<int, Tenant>|null
     */
    private function resolveTenants(mixed $tenantOption): ?Collection
    {
        if (is_string($tenantOption) && trim($tenantOption) !== '') {
            $raw = trim($tenantOption);
            $query = Tenant::query();

            if (ctype_digit($raw)) {
                $query->where('id', (int) $raw);
            } else {
                $query->where('code', $raw);
            }

            $tenant = $query->first();
            if (! $tenant instanceof Tenant) {
                $this->error(sprintf('Tenant "%s" not found.', $raw));

                return null;
            }

            return collect([$tenant]);
        }

        return Tenant::query()
            ->where('status', 'active')
            ->orderBy('id')
            ->get();
    }
}
