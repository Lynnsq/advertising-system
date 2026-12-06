<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Automation;

use App\Domain\Ads\AdScopeGuard;
use App\Domain\Audit\AuditLogger;
use App\Domain\Automation\CircuitBreakerService;
use App\Domain\Automation\DingTalkNotifier;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Alerts\EvaluateAlertsRequest;
use App\Http\Requests\Alerts\StoreAlertRuleRequest;
use App\Http\Requests\Alerts\TestDingTalkRequest;
use App\Http\Requests\Alerts\UpdateAlertRuleRequest;
use App\Http\Resources\Alerts\AlertLogResource;
use App\Http\Resources\Alerts\AlertRuleResource;
use App\Models\AdAccount;
use App\Models\AlertRule;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertRuleController extends Controller
{
    /**
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = [
        'id',
        'name',
        'metric_type',
        'severity',
        'threshold_value',
        'delivery_mode',
        'is_enabled',
        'last_triggered_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly DingTalkNotifier $dingTalkNotifier,
        private readonly CircuitBreakerService $circuitBreakerService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AlertRule::query()
            ->with(['adAccount'])
            ->withCount('logs');

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where('name', 'like', $term);
        }

        $adAccountId = $request->query('ad_account_id');
        if (is_numeric($adAccountId) && (int) $adAccountId > 0) {
            $query->where('ad_account_id', (int) $adAccountId);
        }

        $metricType = $request->query('metric_type');
        if (is_string($metricType) && trim($metricType) !== '') {
            $query->where('metric_type', trim($metricType));
        }

        $severity = $request->query('severity');
        if (is_string($severity) && trim($severity) !== '') {
            $query->where('severity', trim($severity));
        }

        $deliveryMode = $request->query('delivery_mode');
        if (is_string($deliveryMode) && trim($deliveryMode) !== '') {
            $query->where('delivery_mode', trim($deliveryMode));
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

        return ApiResponse::success([
            'items' => AlertRuleResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreAlertRuleRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $adAccountId = isset($validated['ad_account_id']) && is_numeric($validated['ad_account_id'])
            ? (int) $validated['ad_account_id']
            : null;

        if ($adAccountId === null) {
            $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
            if (! $user->is_platform_admin && ! $scope->isAll()) {
                return ApiResponse::error(
                    ApiResponse::CODE_FORBIDDEN,
                    'Restricted data scope users cannot create tenant-wide alert rules',
                    403,
                );
            }
        } else {
            $adAccount = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdAccount => AdAccount::query()->find($adAccountId),
            );

            if (! $adAccount instanceof AdAccount) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad account does not belong to current tenant', 422);
            }

            if (! $this->scopeGuard->allowsAdAccount($user, $adAccount)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $webhookUrl = isset($validated['webhook_url'])
            && is_string($validated['webhook_url'])
            && trim($validated['webhook_url']) !== ''
            && ! $this->dingTalkNotifier->isMaskedValue($validated['webhook_url'])
            ? trim($validated['webhook_url'])
            : null;

        $webhookSecret = isset($validated['webhook_secret'])
            && is_string($validated['webhook_secret'])
            && trim($validated['webhook_secret']) !== ''
            && ! $this->dingTalkNotifier->isMaskedValue($validated['webhook_secret'])
            ? trim($validated['webhook_secret'])
            : null;

        /** @var AlertRule $rule */
        $rule = AlertRule::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => $adAccountId,
            'name' => $validated['name'],
            'metric_type' => $validated['metric_type'],
            'severity' => $validated['severity'] ?? 'warning',
            'threshold_value' => $this->metricsCalculator->normalizeDecimal($validated['threshold_value'], 4),
            'comparison_window_hours' => (int) ($validated['comparison_window_hours'] ?? 24),
            'auto_circuit_break' => (bool) ($validated['auto_circuit_break'] ?? false),
            'channel' => $validated['channel'] ?? 'dingtalk',
            'delivery_mode' => $validated['delivery_mode'] ?? 'mock',
            'webhook_url_encrypted' => $webhookUrl,
            'webhook_secret_encrypted' => $webhookSecret,
            'cooldown_minutes' => (int) ($validated['cooldown_minutes'] ?? 60),
            'is_enabled' => (bool) ($validated['is_enabled'] ?? true),
            'extra_config' => $validated['extra_config'] ?? null,
        ]);

        $rule->load('adAccount')->loadCount('logs');

        $this->auditLogger->log(
            module: 'alerts',
            action: 'create_alert_rule',
            auditableType: AlertRule::class,
            auditableId: $rule->id,
            after: $this->auditSafeSnapshot($rule),
            actorType: 'human',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success((new AlertRuleResource($rule))->resolve($request), 'ok', 201);
    }

    public function show(Request $request, string $alertRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $alertRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new AlertRuleResource($resolved))->resolve($request));
    }

    public function update(UpdateAlertRuleRequest $request, string $alertRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $alertRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $tenantId = (int) $resolved->tenant_id;
        $validated = $request->validated();
        $before = $this->auditSafeSnapshot($resolved);

        $updates = [];

        if (array_key_exists('ad_account_id', $validated)) {
            $newAccountId = $validated['ad_account_id'] !== null && is_numeric($validated['ad_account_id'])
                ? (int) $validated['ad_account_id']
                : null;

            if ($newAccountId === null) {
                $scope = $this->dataScopeResolver->resolveForUser($user, $tenantId);
                if (! $user->is_platform_admin && ! $scope->isAll()) {
                    return ApiResponse::error(
                        ApiResponse::CODE_FORBIDDEN,
                        'Restricted data scope users cannot set alert rule to tenant-wide',
                        403,
                    );
                }
            } else {
                $adAccount = $this->dataScopeResolver->withoutAdDataScope(
                    static fn (): ?AdAccount => AdAccount::query()->find($newAccountId),
                );

                if (! $adAccount instanceof AdAccount) {
                    return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad account does not belong to current tenant', 422);
                }

                if (! $this->scopeGuard->allowsAdAccount($user, $adAccount)) {
                    return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
                }
            }

            $updates['ad_account_id'] = $newAccountId;
        }

        foreach (['name', 'metric_type', 'severity', 'channel', 'delivery_mode', 'extra_config'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = $validated[$field];
            }
        }

        if (array_key_exists('threshold_value', $validated)) {
            $updates['threshold_value'] = $this->metricsCalculator->normalizeDecimal($validated['threshold_value'], 4);
        }

        foreach (['comparison_window_hours', 'cooldown_minutes'] as $intField) {
            if (array_key_exists($intField, $validated)) {
                $updates[$intField] = (int) $validated[$intField];
            }
        }

        foreach (['auto_circuit_break', 'is_enabled'] as $boolField) {
            if (array_key_exists($boolField, $validated)) {
                $updates[$boolField] = (bool) $validated[$boolField];
            }
        }

        if ((bool) ($validated['clear_webhook'] ?? false) === true) {
            $updates['webhook_url_encrypted'] = null;
            $updates['webhook_secret_encrypted'] = null;
        } else {
            if (
                array_key_exists('webhook_url', $validated)
                && is_string($validated['webhook_url'])
                && trim($validated['webhook_url']) !== ''
                && ! $this->dingTalkNotifier->isMaskedValue($validated['webhook_url'])
            ) {
                $updates['webhook_url_encrypted'] = trim($validated['webhook_url']);
            }

            if (
                array_key_exists('webhook_secret', $validated)
                && is_string($validated['webhook_secret'])
                && trim($validated['webhook_secret']) !== ''
                && ! $this->dingTalkNotifier->isMaskedValue($validated['webhook_secret'])
            ) {
                $updates['webhook_secret_encrypted'] = trim($validated['webhook_secret']);
            }
        }

        $resolved->forceFill($updates)->save();
        $fresh = $resolved->fresh(['adAccount']) ?? $resolved;
        $fresh->loadCount('logs');

        $this->auditLogger->log(
            module: 'alerts',
            action: 'update_alert_rule',
            auditableType: AlertRule::class,
            auditableId: $fresh->id,
            before: $before,
            after: $this->auditSafeSnapshot($fresh),
            actorType: 'human',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success((new AlertRuleResource($fresh))->resolve($request));
    }

    public function destroy(Request $request, string $alertRule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedRule($user, $alertRule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $this->auditSafeSnapshot($resolved);
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'alerts',
            action: 'delete_alert_rule',
            auditableType: AlertRule::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function testDingTalk(TestDingTalkRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $rule = null;
        if (isset($validated['alert_rule_id']) && is_numeric($validated['alert_rule_id'])) {
            $ruleId = (int) $validated['alert_rule_id'];
            $rule = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AlertRule => AlertRule::query()->find($ruleId),
            );

            if (! $rule instanceof AlertRule) {
                return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Alert rule not found', 404);
            }

            if (! $this->scopeGuard->allowsAlertRule($user, $rule)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $log = $this->dingTalkNotifier->sendTest(
            tenantId: $tenantId,
            rule: $rule,
            deliveryMode: isset($validated['delivery_mode']) && is_string($validated['delivery_mode'])
                ? $validated['delivery_mode']
                : null,
            explicitWebhookUrl: isset($validated['webhook_url']) && is_string($validated['webhook_url'])
                ? $validated['webhook_url']
                : null,
            explicitSecret: isset($validated['webhook_secret']) && is_string($validated['webhook_secret'])
                ? $validated['webhook_secret']
                : null,
            title: isset($validated['title']) && is_string($validated['title'])
                ? $validated['title']
                : null,
            message: isset($validated['message']) && is_string($validated['message'])
                ? $validated['message']
                : null,
        );

        $success = in_array($log->delivery_status, ['sent', 'mock_sent'], true);

        $this->auditLogger->log(
            module: 'alerts',
            action: 'test_dingtalk',
            auditableType: AlertRule::class,
            auditableId: $rule?->id,
            after: [
                'alert_log_id' => (int) $log->id,
                'delivery_mode' => $log->delivery_mode,
                'delivery_status' => $log->delivery_status,
                'webhook_target_masked' => $log->webhook_target_masked,
                'http_status' => $log->http_status,
            ],
            actorType: 'human',
            executionStatus: $success ? 'success' : 'failed',
            errorMessage: $log->error_message,
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success([
            'success' => $success,
            'delivery_mode' => $log->delivery_mode,
            'delivery_status' => $log->delivery_status,
            'webhook_target_masked' => $log->webhook_target_masked,
            'http_status' => $log->http_status,
            'response_receipt' => $log->response_receipt,
            'error_message' => $log->error_message,
            'alert_log' => (new AlertLogResource($log))->resolve($request),
            'sent_at' => $log->sent_at?->utc()->toIso8601ZuluString(),
        ]);
    }

    public function evaluate(EvaluateAlertsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        if (isset($validated['alert_rule_id']) && is_numeric($validated['alert_rule_id'])) {
            $ruleId = (int) $validated['alert_rule_id'];
            $rule = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AlertRule => AlertRule::query()->find($ruleId),
            );

            if (! $rule instanceof AlertRule) {
                return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Alert rule not found', 404);
            }

            if (! $this->scopeGuard->allowsAlertRule($user, $rule)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        if (isset($validated['ad_account_id']) && is_numeric($validated['ad_account_id'])) {
            $accountId = (int) $validated['ad_account_id'];
            $account = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdAccount => AdAccount::query()->find($accountId),
            );

            if (! $account instanceof AdAccount) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad account does not belong to current tenant', 422);
            }

            if (! $this->scopeGuard->allowsAdAccount($user, $account)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $filters = array_filter([
            'alert_rule_id' => $validated['alert_rule_id'] ?? null,
            'ad_account_id' => $validated['ad_account_id'] ?? null,
            'metric_type' => $validated['metric_type'] ?? null,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $force = (bool) ($validated['force'] ?? false);
        $simulatedMetrics = is_array($validated['simulated_metrics'] ?? null)
            ? $validated['simulated_metrics']
            : null;

        $result = $this->circuitBreakerService->evaluateForTenant(
            tenantId: $tenantId,
            filters: $filters,
            dryRun: $dryRun,
            force: $force,
            simulatedMetrics: $simulatedMetrics,
            actor: $user,
        );

        $this->auditLogger->log(
            module: 'alerts',
            action: 'evaluate_alert_rules',
            auditableType: AlertRule::class,
            auditableId: isset($validated['alert_rule_id']) ? (int) $validated['alert_rule_id'] : null,
            after: [
                'dry_run' => $dryRun,
                'force' => $force,
                'evaluated_rules' => $result['evaluated_rules'],
                'triggered_count' => $result['triggered_count'],
                'circuit_breaker_count' => $result['circuit_breaker_count'],
                'skipped_cooldown_count' => $result['skipped_cooldown_count'],
            ],
            actorType: 'human',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success([
            'evaluated_rules' => $result['evaluated_rules'],
            'triggered_count' => $result['triggered_count'],
            'circuit_breaker_count' => $result['circuit_breaker_count'],
            'skipped_cooldown_count' => $result['skipped_cooldown_count'],
            'logs' => AlertLogResource::collection($result['logs'])->resolve($request),
        ]);
    }

    private function findScopedRule(User $user, string $rawId): AlertRule|JsonResponse
    {
        if (! ctype_digit($rawId) || (int) $rawId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Alert rule not found', 404);
        }

        $id = (int) $rawId;

        $record = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AlertRule => AlertRule::query()
                ->with(['adAccount'])
                ->withCount('logs')
                ->find($id),
        );

        if (! $record instanceof AlertRule) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Alert rule not found', 404);
        }

        if (! $this->scopeGuard->allowsAlertRule($user, $record)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSafeSnapshot(AlertRule $rule): array
    {
        $snapshot = $rule->toArray();
        unset($snapshot['webhook_url_encrypted'], $snapshot['webhook_secret_encrypted']);

        $snapshot['masked_webhook_url'] = $rule->maskedWebhookUrl();
        $snapshot['has_webhook_url'] = $rule->decryptedWebhookUrlSafely() !== null;
        $snapshot['has_webhook_secret'] = $rule->hasWebhookSecret();

        return $snapshot;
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
