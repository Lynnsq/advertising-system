<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Iam;

use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Iam\ListAuditLogsRequest;
use App\Http\Resources\Iam\AuditLogResource;
use App\Models\AuditLog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class AuditLogController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(ListAuditLogsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $query = AuditLog::query();

        if ($this->tenantContext->isPlatformScope() && isset($validated['tenant_id'])) {
            $query->where('tenant_id', (int) $validated['tenant_id']);
        }

        $keyword = $validated['keyword'] ?? null;
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('actor_name', 'like', $term)
                    ->orWhere('module', 'like', $term)
                    ->orWhere('action', 'like', $term)
                    ->orWhere('auditable_type', 'like', $term)
                    ->orWhere('trace_id', 'like', $term);
            });
        }

        foreach (['actor_type', 'module', 'action', 'execution_status', 'trace_id'] as $filter) {
            $value = $validated[$filter] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $query->where($filter, trim($value));
            }
        }

        $dateFrom = $validated['date_from'] ?? null;
        if (is_string($dateFrom) && trim($dateFrom) !== '') {
            $trimmedFrom = trim($dateFrom);
            $parsedFrom = Carbon::parse($trimmedFrom, 'UTC');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedFrom) === 1) {
                $parsedFrom = $parsedFrom->startOfDay();
            }
            $query->where('created_at', '>=', $parsedFrom->utc());
        }

        $dateTo = $validated['date_to'] ?? null;
        if (is_string($dateTo) && trim($dateTo) !== '') {
            $trimmedTo = trim($dateTo);
            $parsedTo = Carbon::parse($trimmedTo, 'UTC');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedTo) === 1) {
                $parsedTo = $parsedTo->endOfDay();
            }
            $query->where('created_at', '<=', $parsedTo->utc());
        }

        $perPage = min(100, max(1, (int) ($validated['per_page'] ?? 20)));
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => AuditLogResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(int|string $auditLog): JsonResponse
    {
        $idStr = (string) $auditLog;
        if (! ctype_digit($idStr) || (int) $idStr <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Audit log not found', 404);
        }

        $record = AuditLog::query()->find((int) $idStr);

        if (! $record instanceof AuditLog) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Audit log not found', 404);
        }

        return ApiResponse::success((new AuditLogResource($record))->resolve());
    }
}
