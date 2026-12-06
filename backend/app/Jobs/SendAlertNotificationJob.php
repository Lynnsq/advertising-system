<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Automation\DingTalkNotifier;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AlertLog;
use App\Models\AlertRule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendAlertNotificationJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $alertLogId,
    ) {
        $this->onQueue('alerts');
    }

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        DingTalkNotifier $notifier,
    ): void {
        $log = AlertLog::withoutGlobalScopes()->find($this->alertLogId);
        if (! $log instanceof AlertLog) {
            return;
        }

        $tenantContext->runInTenant((int) $log->tenant_id, static function () use ($log, $dataScopeResolver, $notifier): void {
            $dataScopeResolver->withoutAdDataScope(static function () use ($log, $notifier): void {
                $rule = $log->alert_rule_id !== null
                    ? AlertRule::withTrashed()->find((int) $log->alert_rule_id)
                    : null;

                $notifier->deliverLog($log, $rule instanceof AlertRule ? $rule : null);
            });
        });
    }
}
