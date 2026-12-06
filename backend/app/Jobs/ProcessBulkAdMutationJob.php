<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Ads\BulkAdMutationService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AsyncTask;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Throwable;

class ProcessBulkAdMutationJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $taskId,
    ) {
        $this->onQueue('bulk_ops');
    }

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        BulkAdMutationService $bulkService,
    ): void {
        $task = AsyncTask::withoutGlobalScopes()->find($this->taskId);
        if (! $task instanceof AsyncTask) {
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

        $tenantContext->runInTenant((int) $task->tenant_id, static function () use ($task, $user, $bulkService, $dataScopeResolver): void {
            $task->forceFill([
                'status' => 'running',
                'started_at' => Carbon::now('UTC'),
                'progress' => 5,
            ])->save();

            try {
                $dataScopeResolver->withoutAdDataScope(static function () use ($bulkService, $task, $user): void {
                    $bulkService->executeAsyncTask($task, $user);
                });
            } catch (Throwable $e) {
                $task->forceFill([
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'finished_at' => Carbon::now('UTC'),
                ])->save();
            }
        });
    }
}
