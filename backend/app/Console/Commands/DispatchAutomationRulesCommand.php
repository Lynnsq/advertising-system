<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Automation\RuleEngineService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AutomationRule;
use App\Models\Tenant;
use Cron\CronExpression;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class DispatchAutomationRulesCommand extends Command
{
    protected $signature = 'automation:run-rules
                            {--tenant= : Tenant ID or code}
                            {--rule= : Specific rule ID}';

    protected $description = 'Evaluate and dispatch due automation rules (auto and approval modes).';

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        RuleEngineService $ruleEngine,
    ): int {
        $tenantOpt = $this->option('tenant');
        $ruleOpt = $this->option('rule');
        $specificRuleId = is_string($ruleOpt) && ctype_digit(trim($ruleOpt)) ? (int) trim($ruleOpt) : null;

        if (is_string($ruleOpt) && trim($ruleOpt) !== '' && $specificRuleId === null) {
            $this->error("Invalid --rule ID '{$ruleOpt}'.");

            return self::FAILURE;
        }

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
            $this->warn('No matching active tenants found for automation rules dispatch.');

            return is_string($tenantOpt) && trim($tenantOpt) !== '' ? self::FAILURE : self::SUCCESS;
        }

        $nowUtc = Carbon::now('UTC');
        $dispatchedTotal = 0;

        foreach ($tenants as $tenant) {
            $tenantDispatched = $tenantContext->runInTenant(
                (int) $tenant->id,
                function () use ($dataScopeResolver, $ruleEngine, $tenant, $specificRuleId, $nowUtc): int {
                    return $dataScopeResolver->withoutAdDataScope(function () use ($ruleEngine, $tenant, $specificRuleId, $nowUtc): int {
                        $query = AutomationRule::query()
                            ->where('is_enabled', true)
                            ->orderBy('id');

                        if ($specificRuleId !== null) {
                            $query->where('id', $specificRuleId);
                        } else {
                            $query->whereIn('execution_mode', ['auto', 'approval']);
                        }

                        $rules = $query->get();
                        $count = 0;

                        foreach ($rules as $rule) {
                            if ($specificRuleId === null && ! $this->isRuleDue($rule, $nowUtc)) {
                                continue;
                            }

                            $run = $ruleEngine->triggerExecution($rule, null);
                            $count++;

                            $this->info(sprintf(
                                '[%s] rule=#%d (%s) -> run=#%d mode=%s status=%s matched=%d',
                                $tenant->code,
                                $rule->id,
                                $rule->name,
                                $run->id,
                                $run->run_mode,
                                $run->status,
                                $run->matched_count,
                            ));
                        }

                        return $count;
                    });
                },
            );

            $dispatchedTotal += $tenantDispatched;
        }

        $this->info("Dispatched {$dispatchedTotal} automation rule run(s).");

        return self::SUCCESS;
    }

    private function isRuleDue(AutomationRule $rule, Carbon $nowUtc): bool
    {
        if ($rule->last_run_at === null) {
            return true;
        }

        $cronExpr = trim((string) $rule->schedule_cron);
        if ($cronExpr === '') {
            $cronExpr = '0 * * * *';
        }

        try {
            $cron = new CronExpression($cronExpr);
            $prevRun = $cron->getPreviousRunDate($nowUtc->toDateTimeImmutable(), 0, true);

            return $prevRun->getTimestamp() > $rule->last_run_at->getTimestamp();
        } catch (Throwable) {
            return $rule->last_run_at->lte($nowUtc->copy()->subHour());
        }
    }
}
