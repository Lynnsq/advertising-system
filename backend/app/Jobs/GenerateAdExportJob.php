<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Export\AdExportDatasetBuilder;
use App\Domain\Export\AdExportWriterFactory;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AsyncTask;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use Generator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GenerateAdExportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $taskId,
    ) {
        $this->onQueue('exports');
    }

    public function handle(
        TenantContext $tenantContext,
        DataScopeResolver $dataScopeResolver,
        AdExportDatasetBuilder $datasetBuilder,
        AdExportWriterFactory $writerFactory,
    ): void {
        $task = AsyncTask::withoutGlobalScopes()->find($this->taskId);

        if (! $task instanceof AsyncTask) {
            return;
        }

        $user = User::withoutGlobalScope(TenantScope::class)->find((int) $task->user_id);

        if (! $user instanceof User || $user->status !== 'active') {
            $task->forceFill([
                'status' => 'failed',
                'error_message' => 'Requesting user not found or inactive.',
                'finished_at' => Carbon::now('UTC'),
            ])->save();

            return;
        }

        if (! $user->is_platform_admin && (int) $user->tenant_id !== (int) $task->tenant_id) {
            $task->forceFill([
                'status' => 'failed',
                'error_message' => 'Requesting user does not belong to task tenant.',
                'finished_at' => Carbon::now('UTC'),
            ])->save();

            return;
        }

        $previousUser = auth()->hasUser() ? auth()->user() : null;

        try {
            $tenantContext->runInTenant((int) $task->tenant_id, function () use (
                $task,
                $user,
                $tenantContext,
                $dataScopeResolver,
                $datasetBuilder,
                $writerFactory,
            ): void {
                auth()->setUser($user);
                $user->unsetRelation('roles');
                $user->unsetRelation('permissions');

                // Ensure DataScopeResolver is exercised in the task tenant context.
                $dataScopeResolver->resolveForUser($user, (int) $task->tenant_id);

                $absolutePath = null;

                try {
                    $payload = is_array($task->payload) ? $task->payload : [];
                    $dataset = (string) ($payload['dataset'] ?? '');
                    $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];
                    $window = strtolower(trim((string) ($payload['attribution_window'] ?? '14d')));
                    if (! in_array($window, ['3d', '14d', '30d'], true)) {
                        $window = '14d';
                    }

                    $tenantDefaultCurrency = $tenantContext->tenant()?->default_currency ?? 'USD';
                    $rawDisplayCurrency = $payload['display_currency'] ?? $tenantDefaultCurrency;
                    $displayCurrency = strtoupper(trim(is_string($rawDisplayCurrency) && trim($rawDisplayCurrency) !== '' ? $rawDisplayCurrency : 'USD'));

                    $format = strtolower(trim((string) ($task->format ?? 'csv')));
                    $startedAt = Carbon::now('UTC');

                    $filtersForCount = [
                        ...$filters,
                        'attribution_window' => $window,
                        'display_currency' => $displayCurrency,
                    ];
                    $totalRows = $datasetBuilder->countRows($user, $dataset, $filtersForCount);

                    $task->forceFill([
                        'status' => 'running',
                        'started_at' => $startedAt,
                        'progress' => 5,
                        'total_rows' => $totalRows,
                        'processed_rows' => 0,
                        'error_message' => null,
                    ])->save();

                    $timestamp = $startedAt->format('YmdHis');
                    $relativePath = "exports/tenant_{$task->tenant_id}/task_{$task->id}_{$timestamp}.{$format}";
                    $absolutePath = Storage::disk('local')->path($relativePath);
                    $fileName = "walmart_ads_{$dataset}_{$timestamp}.{$format}";

                    $headers = $datasetBuilder->headers($dataset, $window, $displayCurrency);

                    $writeResult = $writerFactory->write(
                        format: $format,
                        filePath: $absolutePath,
                        headers: $headers,
                        rows: static fn (): Generator => $datasetBuilder->iterateRows($user, $dataset, $filters, $window, $displayCurrency),
                        onProgress: static function (int $processedRows) use ($task, $totalRows): void {
                            $progress = $totalRows > 0
                                ? min(95, max(5, intdiv($processedRows * 90, $totalRows) + 5))
                                : 50;

                            $task->forceFill([
                                'processed_rows' => $processedRows,
                                'progress' => $progress,
                            ])->save();
                        },
                    );

                    $rowCount = (int) $writeResult['row_count'];
                    $finishedAt = Carbon::now('UTC');

                    $task->forceFill([
                        'status' => 'completed',
                        'progress' => 100,
                        'total_rows' => max($totalRows, $rowCount),
                        'processed_rows' => $rowCount,
                        'file_path' => $relativePath,
                        'file_name' => $fileName,
                        'file_size' => (int) $writeResult['file_size'],
                        'result_summary' => [
                            'dataset' => $dataset,
                            'format' => $format,
                            'attribution_window' => $window,
                            'display_currency' => $displayCurrency,
                            'row_count' => $rowCount,
                            'filters' => $filters,
                        ],
                        'error_message' => null,
                        'finished_at' => $finishedAt,
                        'expires_at' => $finishedAt->copy()->addDays(7),
                    ])->save();
                } catch (Throwable $e) {
                    if ($absolutePath !== null && is_file($absolutePath)) {
                        @unlink($absolutePath);
                    }

                    $task->forceFill([
                        'status' => 'failed',
                        'error_message' => mb_substr($e->getMessage(), 0, 2000),
                        'finished_at' => Carbon::now('UTC'),
                    ])->save();

                    report($e);
                }
            });
        } finally {
            if ($previousUser !== null) {
                auth()->setUser($previousUser);
            } else {
                auth()->forgetUser();
            }
        }
    }
}
