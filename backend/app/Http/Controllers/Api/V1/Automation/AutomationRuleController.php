<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Automation;

use App\Domain\Ads\AdScopeGuard;
use App\Domain\Audit\AuditLogger;
use App\Domain\Automation\RuleEngineService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Automation\StoreAutomationRuleRequest;
use App\Http\Requests\Automation\UpdateAutomationRuleRequest;
use App\Http\Resources\Automation\AutomationRuleResource;
use App\Http\Resources\Automation\AutomationRuleRunResource;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AutomationRuleController extends Controller
{
    /**
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = [
        'id',
        'name',
        'entity_type',
        'execution_mode',
        'cooldown_hours',
        'is_enabled',
        'last_run_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly RuleEngineService $ruleEngine,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();

        $query = AutomationRule::query()->withCount('runs');

        $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
        if (! $user->is_platform_admin && ! $scope->isAll()) {
            $allTenantRules = AutomationRule::query()->get(['id', 'scope_filter']);
            $allowedIds = [];
            foreach ($allTenantRules as $rule) {
                $scopeFilter = is_array($rule->scope_filter) ? $rule->scope_filter : [];
                if ($this->scopeGuard->allowsAutomationScopeFilter($user, $scopeFilter)) {
                    $allowedIds[] = (int) $rule->id;
                }
            }

            if ($allowedIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('id', $allowedIds);
            }
        }

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        $entityType = $request->query('entity_type');
        if (is_string($entityType) && trim($entityType) !== '') {
            $query->where('entity_type', strtolower(trim($entityType)));
        }

        $executionMode = $request->query('execution_mode');
        if (is_string($executionMode) && trim($executionMode) !== '') {
            $query->where('execution_mode', strtolower(trim($executionMode)));
        }

        $isEnabled = $this->parseBoolQuery($request->query('is_enabled'));
        if ($isEnabled !== null) {
            $query->where('is_enabled', $isEnabled);
        }

        $rawSortBy = is_string($request->query('sort_by')) ? trim((string) $request->query('sort_by')) : '';
        $sortBy = in_array($rawSortBy, self::SORTABLE_COLUMNS, true) ? $rawSortBy : 'id';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'asc'
            ? 'asc'
            : 'desc';

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);

        $items = $paginator->items();
        $ruleIds = array_map(static fn (AutomationRule $r): int => (int) $r->id, $items);

        if ($ruleIds !== []) {
            $latestRuns = AutomationRuleRun::query()
                ->with(['rule' => static fn ($q) => $q->withTrashed(), 'triggeredBy', 'decidedBy'])
                ->whereIn('rule_id', $ruleIds)
                ->orderByDesc('id')
                ->get()
                ->unique('rule_id')
                ->keyBy('rule_id');

            foreach ($items as $item) {
                $item->setAttribute('computed_latest_run', $latestRuns->get((int) $item->id));
            }
        }

        return ApiResponse::success([
            'items' => AutomationRuleResource::collection($items)->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreAutomationRuleRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $scopeFilter = is_array($validated['scope_filter'] ?? null) ? $validated['scope_filter'] : [];
        if (! $this->scopeGuard->allowsAutomationScopeFilter($user, $scopeFilter)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope for rule scope_filter', 403);
        }

        /** @var AutomationRule $rule */
        $rule = AutomationRule::query()->create([
            'tenant_id' => $tenantId,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'entity_type' => $validated['entity_type'],
            'scope_filter' => $scopeFilter !== [] ? $scopeFilter : null,
            'conditions' => $validated['conditions'],
            'actions' => array_values($validated['actions']),
            'execution_mode' => $validated['execution_mode'],
            'schedule_cron' => isset($validated['schedule_cron']) && is_string($validated['schedule_cron']) && $validated['schedule_cron'] !== ''
                ? $validated['schedule_cron']
                : '0 * * * *',
            'cooldown_hours' => (int) ($validated['cooldown_hours'] ?? 24),
            'is_enabled' => (bool) ($validated['is_enabled'] ?? true),
        ]);

        $fresh = $rule->fresh() ?? $rule;
        $fresh->loadCount('runs');

        $this->auditLogger->log(
            module: 'automation',
            action: 'create_automation_rule',
            auditableType: AutomationRule::class,
            auditableId: $fresh->id,
            after: $fresh->toArray(),
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success((new AutomationRuleResource($fresh))->resolve($request), 'ok', 201);
    }

    public function show(Request $request, string $automationRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $automationRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $resolved->loadCount('runs');
        $latestRun = AutomationRuleRun::query()
            ->with(['rule' => static fn ($q) => $q->withTrashed(), 'triggeredBy', 'decidedBy'])
            ->where('rule_id', (int) $resolved->id)
            ->orderByDesc('id')
            ->first();
        $resolved->setAttribute('computed_latest_run', $latestRun);

        return ApiResponse::success((new AutomationRuleResource($resolved))->resolve($request));
    }

    public function update(UpdateAutomationRuleRequest $request, string $automationRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $automationRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();

        if (array_key_exists('scope_filter', $validated)) {
            $newScopeFilter = is_array($validated['scope_filter']) ? $validated['scope_filter'] : [];
            if (! $this->scopeGuard->allowsAutomationScopeFilter($user, $newScopeFilter)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope for rule scope_filter', 403);
            }
            $validated['scope_filter'] = $newScopeFilter !== [] ? $newScopeFilter : null;
        }

        if (array_key_exists('actions', $validated) && is_array($validated['actions'])) {
            $validated['actions'] = array_values($validated['actions']);
        }

        if (array_key_exists('schedule_cron', $validated) && ($validated['schedule_cron'] === null || $validated['schedule_cron'] === '')) {
            $validated['schedule_cron'] = '0 * * * *';
        }

        $before = $resolved->toArray();
        $resolved->forceFill($validated)->save();

        $fresh = $resolved->fresh() ?? $resolved;
        $fresh->loadCount('runs');
        $latestRun = AutomationRuleRun::query()
            ->with(['rule' => static fn ($q) => $q->withTrashed(), 'triggeredBy', 'decidedBy'])
            ->where('rule_id', (int) $fresh->id)
            ->orderByDesc('id')
            ->first();
        $fresh->setAttribute('computed_latest_run', $latestRun);

        $this->auditLogger->log(
            module: 'automation',
            action: 'update_automation_rule',
            auditableType: AutomationRule::class,
            auditableId: $fresh->id,
            before: $before,
            after: $fresh->toArray(),
            actorType: 'human',
            executionStatus: 'success',
            tenantId: (int) $fresh->tenant_id,
            actor: $user,
        );

        return ApiResponse::success((new AutomationRuleResource($fresh))->resolve($request));
    }

    public function destroy(Request $request, string $automationRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $automationRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'automation',
            action: 'delete_automation_rule',
            auditableType: AutomationRule::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function dryRun(Request $request, string $automationRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $automationRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $run = $this->ruleEngine->runDryRun($resolved, $user);

        return ApiResponse::success((new AutomationRuleRunResource($run))->resolve($request));
    }

    public function execute(Request $request, string $automationRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $automationRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $forceDryRun = $request->boolean('force_dry_run', false);
        $run = $this->ruleEngine->triggerExecution($resolved, $user, $forceDryRun);

        return ApiResponse::success((new AutomationRuleRunResource($run))->resolve($request));
    }

    private function findScopedRule(User $user, string $rawRuleId): AutomationRule|JsonResponse
    {
        if (! ctype_digit($rawRuleId) || (int) $rawRuleId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Automation rule not found', 404);
        }

        $ruleId = (int) $rawRuleId;
        $rule = AutomationRule::query()->find($ruleId);

        if (! $rule instanceof AutomationRule) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Automation rule not found', 404);
        }

        $scopeFilter = is_array($rule->scope_filter) ? $rule->scope_filter : [];
        if (! $this->scopeGuard->allowsAutomationScopeFilter($user, $scopeFilter)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $rule;
    }

    private function parseBoolQuery(mixed $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_numeric($raw)) {
            return (int) $raw === 1;
        }
        if (is_string($raw)) {
            $lower = strtolower(trim($raw));
            if (in_array($lower, ['true', '1', 'yes'], true)) {
                return true;
            }
            if (in_array($lower, ['false', '0', 'no'], true)) {
                return false;
            }
        }

        return null;
    }
}
