<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Tasks;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tasks\CreateExportRequest;
use App\Http\Resources\Tasks\AsyncTaskResource;
use App\Jobs\GenerateAdExportJob;
use App\Models\AsyncTask;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;

class ExportController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function store(CreateExportRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $dataset = (string) $validated['dataset'];
        $format = (string) $validated['format'];
        $filters = is_array($validated['filters'] ?? null) ? $validated['filters'] : [];

        $window = $validated['attribution_window']
            ?? (is_string($filters['attribution_window'] ?? null) ? strtolower(trim($filters['attribution_window'])) : null)
            ?? '14d';
        if (! in_array($window, ['3d', '14d', '30d'], true)) {
            $window = '14d';
        }

        $headerCurrency = $request->header('X-Display-Currency');
        $trimmedHeaderCurrency = is_string($headerCurrency) ? strtoupper(trim($headerCurrency)) : '';
        $filterCurrency = is_string($filters['display_currency'] ?? null) ? strtoupper(trim($filters['display_currency'])) : '';
        $tenantDefaultCurrency = strtoupper(trim((string) ($this->tenantContext->tenant()?->default_currency ?? 'USD')));

        $displayCurrency = $validated['display_currency']
            ?? ($filterCurrency !== '' ? $filterCurrency : null)
            ?? ($trimmedHeaderCurrency !== '' ? $trimmedHeaderCurrency : null)
            ?? ($tenantDefaultCurrency !== '' ? $tenantDefaultCurrency : 'USD');

        $rawHeaderKey = $request->header('X-Idempotency-Key');
        $rawBodyKey = $validated['idempotency_key'] ?? null;
        $idempotencyKey = null;

        if (is_string($rawHeaderKey) && trim($rawHeaderKey) !== '') {
            $idempotencyKey = mb_substr(trim($rawHeaderKey), 0, 128);
        } elseif (is_string($rawBodyKey) && trim($rawBodyKey) !== '') {
            $idempotencyKey = mb_substr(trim($rawBodyKey), 0, 128);
        }

        if ($idempotencyKey !== null) {
            $existing = $this->findTaskByIdempotencyKey($idempotencyKey);

            if ($existing instanceof AsyncTask) {
                if ((int) $existing->user_id !== (int) $user->id && ! $this->isAdmin($user)) {
                    return ApiResponse::error(
                        ApiResponse::CODE_CONFLICT,
                        'Idempotency key is already in use',
                        409,
                    );
                }

                return ApiResponse::success((new AsyncTaskResource($existing))->resolve());
            }
        }

        try {
            $task = AsyncTask::query()->create([
                'tenant_id' => $tenantId,
                'user_id' => (int) $user->id,
                'task_type' => "export_{$dataset}",
                'format' => $format,
                'idempotency_key' => $idempotencyKey,
                'status' => 'pending',
                'progress' => 0,
                'total_rows' => 0,
                'processed_rows' => 0,
                'payload' => [
                    'dataset' => $dataset,
                    'filters' => $filters,
                    'attribution_window' => $window,
                    'display_currency' => $displayCurrency,
                ],
            ]);
        } catch (QueryException $e) {
            if ($idempotencyKey !== null) {
                $existing = $this->findTaskByIdempotencyKey($idempotencyKey);

                if ($existing instanceof AsyncTask) {
                    if ((int) $existing->user_id !== (int) $user->id && ! $this->isAdmin($user)) {
                        return ApiResponse::error(
                            ApiResponse::CODE_CONFLICT,
                            'Idempotency key is already in use',
                            409,
                        );
                    }

                    return ApiResponse::success((new AsyncTaskResource($existing))->resolve());
                }
            }

            throw $e;
        }

        GenerateAdExportJob::dispatch((int) $task->id)->onQueue('exports');

        $freshTask = $task->fresh() ?? $task;
        $freshTask->load([
            'user' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)->withTrashed(),
        ]);

        $this->auditLogger->log(
            module: 'exports',
            action: 'create_export_task',
            auditableType: AsyncTask::class,
            auditableId: $freshTask->id,
            after: [
                'id' => (int) $freshTask->id,
                'task_type' => $freshTask->task_type,
                'format' => $freshTask->format,
                'dataset' => $dataset,
                'attribution_window' => $window,
                'display_currency' => $displayCurrency,
                'status' => $freshTask->status,
            ],
        );

        return ApiResponse::success((new AsyncTaskResource($freshTask))->resolve(), 'ok', 202);
    }

    private function findTaskByIdempotencyKey(string $idempotencyKey): ?AsyncTask
    {
        return AsyncTask::query()
            ->with([
                'user' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)->withTrashed(),
            ])
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    private function isAdmin(User $user): bool
    {
        return $user->is_platform_admin || $user->hasRole('tenant_admin');
    }
}
