<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Reconciliation\ReconciliationService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Throwable;

class RunReconciliationCommand extends Command
{
    protected $signature = 'reconciliation:run
                            {--mode=incremental : Sync mode (incremental or full)}
                            {--tenant= : Tenant ID or code}
                            {--account= : Ad account ID or external_id}';

    protected $description = 'Pull external ad platform changes and reconcile local entities (platform-wins).';

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        ReconciliationService $reconciliationService,
    ): int {
        $modeRaw = $this->option('mode');
        $mode = is_string($modeRaw) ? strtolower(trim($modeRaw)) : 'incremental';
        if (! in_array($mode, ['incremental', 'full'], true)) {
            $this->error("Invalid --mode '{$mode}'. Expected 'incremental' or 'full'.");

            return self::FAILURE;
        }

        $tenantOpt = $this->option('tenant');
        $accountOpt = $this->option('account');

        $tenantsQuery = Tenant::query()->where('status', 'active')->orderBy('id');
        if (is_string($tenantOpt) && trim($tenantOpt) !== '') {
            $trimmedTenant = trim($tenantOpt);
            if (ctype_digit($trimmedTenant)) {
                $tenantsQuery->where('id', (int) $trimmedTenant);
            } else {
                $tenantsQuery->where('code', $trimmedTenant);
            }
        }

        $tenants = $tenantsQuery->get();
        if ($tenants->isEmpty()) {
            $this->warn('No matching active tenants found for reconciliation.');

            return is_string($tenantOpt) && trim($tenantOpt) !== '' ? self::FAILURE : self::SUCCESS;
        }

        $hasAccountFilter = is_string($accountOpt) && trim($accountOpt) !== '';
        $trimmedAccount = $hasAccountFilter ? trim((string) $accountOpt) : '';

        $totalAccounts = 0;
        $totalChanges = 0;
        $totalOverwritten = 0;
        $failures = 0;

        foreach ($tenants as $tenant) {
            $tenantContext->runInTenant(
                (int) $tenant->id,
                function () use (
                    $tenant,
                    $mode,
                    $hasAccountFilter,
                    $trimmedAccount,
                    $dataScopeResolver,
                    $reconciliationService,
                    &$totalAccounts,
                    &$totalChanges,
                    &$totalOverwritten,
                    &$failures,
                ): void {
                    $accounts = $dataScopeResolver->withoutAdDataScope(function () use ($hasAccountFilter, $trimmedAccount) {
                        $query = AdAccount::query()->orderBy('id');

                        if ($hasAccountFilter) {
                            if (ctype_digit($trimmedAccount)) {
                                $query->where('id', (int) $trimmedAccount);
                            } else {
                                $query->where('external_id', $trimmedAccount);
                            }
                        } else {
                            $query->where('status', 'active');
                        }

                        return $query->get();
                    });

                    foreach ($accounts as $account) {
                        $totalAccounts++;

                        try {
                            $log = $reconciliationService->reconcileAccount($account, $mode);
                            $totalChanges += (int) $log->external_changes_count;
                            $totalOverwritten += (int) $log->overwritten_count;

                            $this->info(sprintf(
                                '[%s] account=#%d (%s) mode=%s status=%s changes=%d overwritten=%d log=#%d',
                                $tenant->code,
                                $account->id,
                                $account->external_id,
                                $mode,
                                $log->status,
                                $log->external_changes_count,
                                $log->overwritten_count,
                                $log->id,
                            ));
                        } catch (Throwable $e) {
                            $failures++;
                            $this->error(sprintf(
                                '[%s] account=#%d (%s) failed: %s',
                                $tenant->code,
                                $account->id,
                                $account->external_id,
                                $e->getMessage(),
                            ));
                        }
                    }
                },
            );
        }

        if ($hasAccountFilter && $totalAccounts === 0) {
            $this->error("No matching ad account found for --account={$trimmedAccount}.");

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Reconciliation finished (mode=%s): accounts=%d, external_changes=%d, overwritten=%d, failures=%d.',
            $mode,
            $totalAccounts,
            $totalChanges,
            $totalOverwritten,
            $failures,
        ));

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
