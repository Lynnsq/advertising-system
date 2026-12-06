<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Automation\CircuitBreakerService;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class EvaluateAlertRulesCommand extends Command
{
    protected $signature = 'alerts:evaluate {--tenant= : Tenant ID or code} {--dry-run : Evaluate rules without pausing campaigns or sending webhooks}';

    protected $description = 'Evaluate alert rules and circuit breakers for active tenants';

    public function handle(CircuitBreakerService $circuitBreakerService): int
    {
        $tenants = $this->resolveTenants($this->option('tenant'));
        if ($tenants === null) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $totalEvaluated = 0;
        $totalTriggered = 0;
        $totalCircuitBreakers = 0;
        $totalSkippedCooldown = 0;

        foreach ($tenants as $tenant) {
            $result = $circuitBreakerService->evaluateForTenant(
                tenantId: (int) $tenant->id,
                dryRun: $dryRun,
            );

            $totalEvaluated += (int) $result['evaluated_rules'];
            $totalTriggered += (int) $result['triggered_count'];
            $totalCircuitBreakers += (int) $result['circuit_breaker_count'];
            $totalSkippedCooldown += (int) $result['skipped_cooldown_count'];
        }

        $this->info(sprintf(
            'Alert evaluation finished (dry_run=%s): tenants=%d, evaluated=%d, triggered=%d, circuit_breakers=%d, skipped_cooldown=%d.',
            $dryRun ? 'true' : 'false',
            $tenants->count(),
            $totalEvaluated,
            $totalTriggered,
            $totalCircuitBreakers,
            $totalSkippedCooldown,
        ));

        return self::SUCCESS;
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
