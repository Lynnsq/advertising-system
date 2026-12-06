<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Tasks;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tasks\AsyncTaskResource;
use App\Models\AsyncTask;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AsyncTaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = AsyncTask::query()->with([
            'user' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)->withTrashed(),
        ]);

        if (! $this->isAdmin($user)) {
            $query->where('user_id', (int) $user->id);
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $taskType = $request->query('task_type');
        if (is_string($taskType) && trim($taskType) !== '') {
            $query->where('task_type', trim($taskType));
        }

        $format = $request->query('format');
        if (is_string($format) && trim($format) !== '') {
            $query->where('format', strtolower(trim($format)));
        }

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('task_type', 'like', $term)
                    ->orWhere('file_name', 'like', $term);
            });
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => AsyncTaskResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int|string $task): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $resolved = $this->findAuthorizedTask($user, $task);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new AsyncTaskResource($resolved))->resolve());
    }

    public function download(Request $request, int|string $task): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $resolved = $this->findAuthorizedTask($user, $task);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        if ($resolved->status !== 'completed') {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Task output file is not ready for download',
                409,
            );
        }

        if ($resolved->expires_at !== null && $resolved->expires_at->isPast()) {
            return ApiResponse::error(
                ApiResponse::CODE_NOT_FOUND,
                'Export file has expired',
                404,
            );
        }

        $filePath = is_string($resolved->file_path) ? trim($resolved->file_path) : '';
        if (
            $filePath === ''
            || str_contains($filePath, '..')
            || str_starts_with($filePath, '/')
            || ! Storage::disk('local')->exists($filePath)
        ) {
            return ApiResponse::error(
                ApiResponse::CODE_NOT_FOUND,
                'Export file not found',
                404,
            );
        }

        $format = strtolower((string) ($resolved->format ?? pathinfo($filePath, PATHINFO_EXTENSION)));
        $mimeType = match ($format) {
            'csv' => 'text/csv; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/octet-stream',
        };

        $rawFileName = is_string($resolved->file_name) && trim($resolved->file_name) !== ''
            ? trim($resolved->file_name)
            : basename($filePath);
        $safeFileName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($rawFileName)) ?: "task_{$resolved->id}.bin";

        return Storage::disk('local')->download($filePath, $safeFileName, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Trace-Id' => ApiResponse::resolveTraceId(),
        ]);
    }

    private function findAuthorizedTask(User $user, int|string $rawTaskId): AsyncTask|JsonResponse
    {
        $idString = (string) $rawTaskId;
        if (! ctype_digit($idString) || (int) $idString <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Task not found', 404);
        }

        $record = AsyncTask::query()
            ->with([
                'user' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)->withTrashed(),
            ])
            ->find((int) $idString);

        if (! $record instanceof AsyncTask) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Task not found', 404);
        }

        if (! $this->isAdmin($user) && (int) $record->user_id !== (int) $user->id) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient permissions for task', 403);
        }

        return $record;
    }

    private function isAdmin(User $user): bool
    {
        return $user->is_platform_admin || $user->hasRole('tenant_admin');
    }
}
