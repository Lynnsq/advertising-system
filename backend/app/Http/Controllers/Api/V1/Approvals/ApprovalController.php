<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Approvals;

use App\Domain\Approval\ApprovalService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Approvals\DecideApprovalRequest;
use App\Http\Resources\Approvals\ApprovalRequestResource;
use App\Models\ApprovalRequest;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalController extends Controller
{
    public function __construct(
        private readonly ApprovalService $approvalService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $baseQuery = ApprovalRequest::query();

        if (! $user->is_platform_admin && ! $user->can('approvals.manage')) {
            $baseQuery->where('requester_id', (int) $user->id);
        }

        $countsByStatus = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $pendingCount = (int) ($countsByStatus['pending'] ?? 0);
        $executedCount = (int) ($countsByStatus['executed'] ?? 0);
        $rejectedCount = (int) ($countsByStatus['rejected'] ?? 0);
        $totalCount = 0;
        foreach ($countsByStatus as $count) {
            $totalCount += (int) $count;
        }

        $query = (clone $baseQuery)->with([
            'requester' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class),
            'approver' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class),
        ]);

        $tab = $request->query('tab');
        if (is_string($tab)) {
            $normalizedTab = strtolower(trim($tab));
            if ($normalizedTab === 'pending') {
                $query->where('status', 'pending');
            } elseif ($normalizedTab === 'history') {
                $query->where('status', '!=', 'pending');
            }
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', strtolower(trim($status)));
        }

        $triggerType = $request->query('trigger_type');
        if (is_string($triggerType) && trim($triggerType) !== '') {
            $query->where('trigger_type', strtolower(trim($triggerType)));
        }

        $actionType = $request->query('action_type');
        if (is_string($actionType) && trim($actionType) !== '') {
            $query->where('action_type', trim($actionType));
        }

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('target_summary', 'like', $term)
                    ->orWhere('risk_reason', 'like', $term)
                    ->orWhere('action_type', 'like', $term);
            });
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => ApprovalRequestResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'summary' => [
                'pending' => $pendingCount,
                'executed' => $executedCount,
                'rejected' => $rejectedCount,
                'total' => $totalCount,
            ],
        ]);
    }

    public function show(Request $request, ApprovalRequest $approvalRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (
            ! $user->is_platform_admin
            && ! $user->can('approvals.manage')
            && ($approvalRequest->requester_id === null || (int) $approvalRequest->requester_id !== (int) $user->id)
        ) {
            return ApiResponse::error(
                ApiResponse::CODE_FORBIDDEN,
                'Insufficient permission to view this approval request',
                403,
            );
        }

        $approvalRequest->load([
            'requester' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class),
            'approver' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class),
        ]);

        return ApiResponse::success((new ApprovalRequestResource($approvalRequest))->resolve($request));
    }

    public function approve(DecideApprovalRequest $request, ApprovalRequest $approvalRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $note = is_string($validated['decision_note'] ?? null) ? $validated['decision_note'] : null;

        $updated = $this->approvalService->approve($approvalRequest, $user, $note);

        return ApiResponse::success((new ApprovalRequestResource($updated))->resolve($request));
    }

    public function reject(DecideApprovalRequest $request, ApprovalRequest $approvalRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $note = is_string($validated['decision_note'] ?? null) ? $validated['decision_note'] : null;

        $updated = $this->approvalService->reject($approvalRequest, $user, $note);

        return ApiResponse::success((new ApprovalRequestResource($updated))->resolve($request));
    }
}
