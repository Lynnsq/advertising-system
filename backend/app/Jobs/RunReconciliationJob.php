<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Reconciliation\ReconciliationService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AsyncTask;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

class RunReconciliationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $taskId,
    ) {
        $this->onQueue('sync');
    }

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        ReconciliationService $reconciliationService,
    ): void {
        $task = AsyncTask::withoutGlobalScopes()->find($this->taskId);
        if (! $task instanceof AsyncTask) {
            return;
        }

        if (in_array($task->status, ['completed', 'failed'], true)) {
            return;
        }

        $user = User::withoutGlobalScope(TenantScope::class)->find($task->user_id);
        if (! $user instanceof User) {
            $task->forceFill([
                'status' => 'failed',
                'error_message' => 'Requesting user no longer exists.',
                'finished_at' => Carbon::now('UTC'),
            ])->save();

            return;
        }

        $tenantContext->runInTenant((int) $task->tenant_id, static function () use (
            $task,
            $user,
            $dataScopeResolver,
            $reconciliationService,
        ): void {
            $task->forceFill([
                'status' => 'running',
                'started_at' => $task->started_at ?? Carbon::now('UTC'),
                'progress' => 5,
                'error_message' => null,
            ])->save();

            try {
                $dataScopeResolver->withoutAdDataScope(static function () use (
                    $task,
                    $user,
                    $reconciliationService,
                ): void {
                    $payload = is_array($task->payload) ? $task->payload : [];
                    $syncMode = strtolower(trim((string) ($payload['sync_mode'] ?? 'incremental')));
                    if (! in_array($syncMode, ['incremental', 'full'], true)) {
                        $syncMode = 'incremental';
                    }

                    $hasExplicitAccountIds = array_key_exists('ad_account_ids', $payload);
                    $accountIds = array_values(array_unique(array_filter(
                        array_map(static fn (mixed $id): int => (int) $id, (array) ($payload['ad_account_ids'] ?? [])),
                        static fn (int $id): bool => $id > 0,
                    )));

                    $accounts = match (true) {
                        $hasExplicitAccountIds && $accountIds === [] => collect(),
                        $hasExplicitAccountIds => AdAccount::query()
                            ->whereIn('id', $accountIds)
                            ->orderBy('id')
                            ->get(),
                        default => AdAccount::query()
                            ->where('status', 'active')
                            ->orderBy('id')
                            ->get(),
                    };

                    $options = [];
                    if (isset($payload['simulated_changes']) && is_array($payload['simulated_changes'])) {
                        $options['simulated_changes'] = $payload['simulated_changes'];
                    }
                    if (isset($payload['fault']) && is_string($payload['fault']) && trim($payload['fault']) !== '') {
                        $options['fault'] = trim($payload['fault']);
                    }

                    $total = $accounts->count();
                    $processed = 0;
                    $logIds = [];
                    $externalChangesCount = 0;
                    $overwrittenCount = 0;

                    $task->forceFill([
                        'total_rows' => $total,
                    ])->save();

                    foreach ($accounts as $account) {
                        $log = $reconciliationService->reconcileAccount(
                            account: $account,
                            syncMode: $syncMode,
                            actor: $user,
                            options: $options,
                        );

                        $logIds[] = (int) $log->id;
                        $externalChangesCount += (int) $log->external_changes_count;
                        $overwrittenCount += (int) $log->overwritten_count;
                        $processed++;

                        $progress = $total > 0
                            ? min(95, 5 + intdiv($processed * 90, $total))
                            : 95;

                        $task->forceFill([
                            'processed_rows' => $processed,
                            'progress' => $progress,
                        ])->save();
                    }

                    $task->forceFill([
                        'status' => 'completed',
                        'progress' => 100,
                        'total_rows' => $total,
                        'processed_rows' => $processed,
                        'result_summary' => [
                            'sync_mode' => $syncMode,
                            'accounts_count' => $processed,
                            'log_ids' => $logIds,
                            'external_changes_count' => $externalChangesCount,
                            'overwritten_count' => $overwrittenCount,
                        ],
                        'error_message' => null,
                        'finished_at' => Carbon::now('UTC'),
                    ])->save();
                });
            } catch (Throwable $e) {
                $task->forceFill([
                    'status' => 'failed',
                    'error_message' => Str::limit($e->getMessage(), 2000),
                    'finished_at' => Carbon::now('UTC'),
                ])->save();
            }
        });
    }
}
