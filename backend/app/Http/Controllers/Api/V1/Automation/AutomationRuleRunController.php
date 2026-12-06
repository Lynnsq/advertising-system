<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Automation;

use App\Domain\Ads\AdScopeGuard;
use App\Domain\Automation\RuleEngineService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Automation\DecideRuleRunRequest;
use App\Http\Resources\Automation\AutomationRuleRunResource;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AutomationRuleRunController extends Controller
{
    /**
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = [
        'id',
        'rule_id',
        'run_mode',
        'status',
        'matched_count',
        'executed_count',
        'skipped_count',
        'failed_count',
        'started_at',
        'finished_at',
        'created_at',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly RuleEngineService $ruleEngine,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();

        $query = AutomationRuleRun::query()
            ->with([
                'rule' => static fn ($q) => $q->withTrashed(),
                'triggeredBy',
                'decidedBy',
            ]);

        $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
        if (! $user->is_platform_admin && ! $scope->isAll()) {
            $allTenantRules = AutomationRule::withTrashed()->get(['id', 'scope_filter']);
            $allowedRuleIds = [];
            foreach ($allTenantRules as $rule) {
                $scopeFilter = is_array($rule->scope_filter) ? $rule->scope_filter : [];
                if ($this->scopeGuard->allowsAutomationScopeFilter($user, $scopeFilter)) {
                    $allowedRuleIds[] = (int) $rule->id;
                }
            }

            if ($allowedRuleIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('rule_id', $allowedRuleIds);
            }
        }

        $ruleId = $request->query('rule_id');
        if (is_numeric($ruleId) && (int) $ruleId > 0) {
            $query->where('rule_id', (int) $ruleId);
        }

        $runMode = $request->query('run_mode');
        if (is_string($runMode) && trim($runMode) !== '') {
            $query->where('run_mode', strtolower(trim($runMode)));
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', strtolower(trim($status)));
        }

        $rawSortBy = is_string($request->query('sort_by')) ? trim((string) $request->query('sort_by')) : '';
        $sortBy = in_array($rawSortBy, self::SORTABLE_COLUMNS, true) ? $rawSortBy : 'id';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'asc'
            ? 'asc'
            : 'desc';

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);

        return ApiResponse::success([
            'items' => AutomationRuleRunResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, string $ruleRun): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRun($user, $ruleRun);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new AutomationRuleRunResource($resolved))->resolve($request));
    }

    public function approve(DecideRuleRunRequest $request, string $ruleRun): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRun($user, $ruleRun);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $note = is_string($validated['decision_note'] ?? null) ? $validated['decision_note'] : null;

        try {
            $updated = $this->ruleEngine->approveRun($resolved, $user, $note);
        } catch (ConflictHttpException $e) {
            return ApiResponse::error(ApiResponse::CODE_CONFLICT, $e->getMessage(), 409);
        }

        return ApiResponse::success((new AutomationRuleRunResource($updated))->resolve($request));
    }

    public function reject(DecideRuleRunRequest $request, string $ruleRun): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRun($user, $ruleRun);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();
        $note = is_string($validated['decision_note'] ?? null) ? $validated['decision_note'] : null;

        try {
            $updated = $this->ruleEngine->rejectRun($resolved, $user, $note);
        } catch (ConflictHttpException $e) {
            return ApiResponse::error(ApiResponse::CODE_CONFLICT, $e->getMessage(), 409);
        }

        return ApiResponse::success((new AutomationRuleRunResource($updated))->resolve($request));
    }

    private function findScopedRun(User $user, string $rawRunId): AutomationRuleRun|JsonResponse
    {
        if (! ctype_digit($rawRunId) || (int) $rawRunId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Automation rule run not found', 404);
        }

        $runId = (int) $rawRunId;
        $run = AutomationRuleRun::query()
            ->with([
                'rule' => static fn ($q) => $q->withTrashed(),
                'triggeredBy',
                'decidedBy',
            ])
            ->find($runId);

        if (! $run instanceof AutomationRuleRun) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Automation rule run not found', 404);
        }

        $scopeFilter = ($run->rule instanceof AutomationRule && is_array($run->rule->scope_filter))
            ? $run->rule->scope_filter
            : [];

        if (! $this->scopeGuard->allowsAutomationScopeFilter($user, $scopeFilter)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $run;
    }
}
