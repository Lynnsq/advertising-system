<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Automation\RuleEngineService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AutomationRuleRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

class RunAutomationRuleJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $runId,
    ) {
        $this->onQueue('automation');
    }

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        RuleEngineService $ruleEngine,
    ): void {
        $run = AutomationRuleRun::withoutGlobalScopes()->find($this->runId);
        if (! $run instanceof AutomationRuleRun) {
            return;
        }

        if (in_array($run->status, ['completed', 'partial_failed', 'failed', 'rejected'], true)) {
            return;
        }

        $tenantContext->runInTenant((int) $run->tenant_id, static function () use ($run, $dataScopeResolver, $ruleEngine): void {
            $run->forceFill([
                'status' => 'running',
                'started_at' => $run->started_at ?? Carbon::now('UTC'),
            ])->save();

            try {
                $dataScopeResolver->withoutAdDataScope(static function () use ($ruleEngine, $run): void {
                    $ruleEngine->executeRun($run);
                });
            } catch (Throwable $e) {
                $run->forceFill([
                    'status' => 'failed',
                    'error_message' => Str::limit($e->getMessage(), 1000),
                    'finished_at' => Carbon::now('UTC'),
                ])->save();
            }
        });
    }
}
