<?php

declare(strict_types=1);

namespace App\Domain\Automation;

use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Ads\AdMetricsAggregator;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Approval\ApprovalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\EventAnnotationRecorder;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\RunAutomationRuleJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AdSearchTermMetric;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\Scopes\TenantScope;
use App\Models\StoreDailySale;
use App\Models\User;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class RuleEngineService
{
    /**
     * @var list<string>
     */
    public const array SUPPORTED_ENTITY_TYPES = [
        'campaign',
        'ad_group',
        'keyword',
        'search_term',
        'item',
    ];

    /**
     * @var list<string>
     */
    private const array SUPPORTED_WINDOWS = ['3d', '14d', '30d'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly AdMetricsAggregator $metricsAggregator,
        private readonly WalmartRuleValidator $ruleValidator,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly CurrencyConverter $currencyConverter,
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
    ) {}

    public function runDryRun(AutomationRule $rule, ?User $actor = null): AutomationRuleRun
    {
        $tenantId = (int) $rule->tenant_id;

        return $this->tenantContext->runInTenant($tenantId, function () use ($rule, $actor, $tenantId): AutomationRuleRun {
            $evaluation = $this->evaluateRule($rule, $actor, 'previewed');
            $now = Carbon::now('UTC');

            /** @var AutomationRuleRun $run */
            $run = AutomationRuleRun::query()->create([
                'tenant_id' => $tenantId,
                'rule_id' => (int) $rule->id,
                'triggered_by_user_id' => $actor?->id,
                'run_mode' => 'dry_run',
                'matched_count' => $evaluation['matched_count'],
                'executed_count' => 0,
                'skipped_count' => $evaluation['skipped_count'],
                'failed_count' => 0,
                'preview_items' => $evaluation['preview_items'],
                'status' => 'previewed',
                'started_at' => $now,
                'finished_at' => $now,
            ]);

            return $run->fresh(['rule', 'triggeredBy', 'decidedBy']) ?? $run;
        });
    }

    public function triggerExecution(AutomationRule $rule, ?User $actor = null, bool $forceDryRun = false): AutomationRuleRun
    {
        $mode = $forceDryRun ? 'dry_run' : strtolower(trim((string) $rule->execution_mode));

        if ($mode === 'dry_run') {
            return $this->runDryRun($rule, $actor);
        }

        $tenantId = (int) $rule->tenant_id;

        return $this->tenantContext->runInTenant($tenantId, function () use ($rule, $actor, $tenantId, $mode): AutomationRuleRun {
            if ($mode === 'approval') {
                $evaluation = $this->evaluateRule($rule, $actor, 'pending_approval');
                $now = Carbon::now('UTC');

                /** @var AutomationRuleRun $run */
                $run = AutomationRuleRun::query()->create([
                    'tenant_id' => $tenantId,
                    'rule_id' => (int) $rule->id,
                    'triggered_by_user_id' => $actor?->id,
                    'run_mode' => 'approval',
                    'matched_count' => $evaluation['matched_count'],
                    'executed_count' => 0,
                    'skipped_count' => $evaluation['skipped_count'],
                    'failed_count' => 0,
                    'preview_items' => $evaluation['preview_items'],
                    'status' => 'pending_approval',
                    'started_at' => $now,
                    'finished_at' => null,
                ]);

                $rule->forceFill(['last_run_at' => $now])->save();

                app(ApprovalService::class)->createForAutomationRuleRun($rule, $run, $actor);

                return $run->fresh(['rule', 'triggeredBy', 'decidedBy']) ?? $run;
            }

            if ($mode !== 'auto') {
                throw new InvalidArgumentException("Unsupported automation rule execution mode: {$mode}");
            }

            $evaluation = $this->evaluateRule($rule, $actor, 'queued');

            /** @var AutomationRuleRun $run */
            $run = AutomationRuleRun::query()->create([
                'tenant_id' => $tenantId,
                'rule_id' => (int) $rule->id,
                'triggered_by_user_id' => $actor?->id,
                'run_mode' => 'auto',
                'matched_count' => $evaluation['matched_count'],
                'executed_count' => 0,
                'skipped_count' => $evaluation['skipped_count'],
                'failed_count' => 0,
                'preview_items' => $evaluation['preview_items'],
                'status' => 'queued',
                'started_at' => null,
                'finished_at' => null,
            ]);

            RunAutomationRuleJob::dispatch((int) $run->id)->onQueue('automation');

            return $run->fresh(['rule', 'triggeredBy', 'decidedBy']) ?? $run;
        });
    }

    public function approveRun(AutomationRuleRun $run, User $approver, ?string $note = null): AutomationRuleRun
    {
        if ($run->status !== 'pending_approval') {
            throw new ConflictHttpException('Only pending_approval rule runs can be approved.');
        }

        $tenantId = (int) $run->tenant_id;

        return $this->tenantContext->runInTenant($tenantId, function () use ($run, $approver, $note, $tenantId): AutomationRuleRun {
            $before = $run->toArray();

            $run->forceFill([
                'decided_by_user_id' => (int) $approver->id,
                'decision_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'decided_at' => Carbon::now('UTC'),
            ])->save();

            $fresh = $run->fresh() ?? $run;

            $this->auditLogger->log(
                module: 'automation',
                action: 'automation_rule_run_approve',
                auditableType: AutomationRuleRun::class,
                auditableId: $run->id,
                before: $before,
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'success',
                tenantId: $tenantId,
                actor: $approver,
            );

            $executed = $this->executeRun($fresh, $approver);

            app(ApprovalService::class)->syncRuleRunDecision($executed, 'executed', $approver, $note);

            return $executed;
        });
    }

    public function rejectRun(AutomationRuleRun $run, User $approver, ?string $note = null): AutomationRuleRun
    {
        if ($run->status !== 'pending_approval') {
            throw new ConflictHttpException('Only pending_approval rule runs can be rejected.');
        }

        $tenantId = (int) $run->tenant_id;

        return $this->tenantContext->runInTenant($tenantId, function () use ($run, $approver, $note, $tenantId): AutomationRuleRun {
            $before = $run->toArray();
            $now = Carbon::now('UTC');

            $run->forceFill([
                'status' => 'rejected',
                'decided_by_user_id' => (int) $approver->id,
                'decision_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'decided_at' => $now,
                'finished_at' => $now,
            ])->save();

            $fresh = $run->fresh(['rule', 'triggeredBy', 'decidedBy']) ?? $run;

            $this->auditLogger->log(
                module: 'automation',
                action: 'automation_rule_run_reject',
                auditableType: AutomationRuleRun::class,
                auditableId: $run->id,
                before: $before,
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'success',
                tenantId: $tenantId,
                actor: $approver,
            );

            app(ApprovalService::class)->syncRuleRunDecision($fresh, 'rejected', $approver, $note);

            return $fresh;
        });
    }

    public function executeRun(AutomationRuleRun $run, ?User $actor = null): AutomationRuleRun
    {
        $tenantId = (int) $run->tenant_id;

        return $this->tenantContext->runInTenant($tenantId, function () use ($run, $actor, $tenantId): AutomationRuleRun {
            /** @var AutomationRule|null $rule */
            $rule = AutomationRule::withoutGlobalScopes()->withTrashed()->find($run->rule_id);
            if (! $rule instanceof AutomationRule) {
                throw new RuntimeException("Automation rule #{$run->rule_id} not found for run #{$run->id}.");
            }

            $effectiveActor = $actor;
            if (! $effectiveActor instanceof User && $run->triggered_by_user_id !== null) {
                $triggeredUser = User::withoutGlobalScope(TenantScope::class)->find($run->triggered_by_user_id);
                if ($triggeredUser instanceof User) {
                    $effectiveActor = $triggeredUser;
                }
            }

            $run->forceFill([
                'status' => 'running',
                'started_at' => $run->started_at ?? Carbon::now('UTC'),
            ])->save();

            $previewItems = $run->preview_items;
            $matchedCount = (int) $run->matched_count;

            if ($previewItems === null) {
                $evaluation = $this->evaluateRule($rule, $effectiveActor, 'queued');
                $previewItems = $evaluation['preview_items'];
                $matchedCount = $evaluation['matched_count'];
            }

            $executedCount = 0;
            $skippedCount = 0;
            $failedCount = 0;
            $updatedItems = [];
            $errors = [];

            $this->dataScopeResolver->withoutAdDataScope(function () use (
                &$previewItems,
                &$executedCount,
                &$skippedCount,
                &$failedCount,
                &$updatedItems,
                &$errors,
                $run,
                $rule,
                $tenantId,
                $effectiveActor,
            ): void {
                foreach ($previewItems as $idx => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $itemStatus = (string) ($item['status'] ?? '');
                    if ($itemStatus === 'skipped' || (bool) ($item['skipped'] ?? false)) {
                        $skippedCount++;
                        $updatedItems[] = $item;

                        continue;
                    }

                    $outcomeItem = $this->executePreviewItem(
                        run: $run,
                        rule: $rule,
                        item: $item,
                        index: (int) $idx,
                        tenantId: $tenantId,
                        effectiveActor: $effectiveActor,
                    );

                    if (($outcomeItem['status'] ?? null) === 'executed') {
                        $executedCount++;
                    } elseif (($outcomeItem['status'] ?? null) === 'skipped') {
                        $skippedCount++;
                    } else {
                        $failedCount++;
                        if (isset($outcomeItem['error']) && is_string($outcomeItem['error'])) {
                            $errors[] = $outcomeItem['error'];
                        }
                    }

                    $updatedItems[] = $outcomeItem;
                }
            });

            $finalStatus = match (true) {
                $failedCount === 0 => 'completed',
                $executedCount > 0 => 'partial_failed',
                default => 'failed',
            };

            $finishedAt = Carbon::now('UTC');

            $run->forceFill([
                'matched_count' => $matchedCount,
                'executed_count' => $executedCount,
                'skipped_count' => $skippedCount,
                'failed_count' => $failedCount,
                'preview_items' => $updatedItems,
                'status' => $finalStatus,
                'error_message' => $errors !== [] ? Str::limit($errors[0], 500) : null,
                'finished_at' => $finishedAt,
            ])->save();

            $rule->forceFill(['last_run_at' => $finishedAt])->save();

            return $run->fresh(['rule', 'triggeredBy', 'decidedBy']) ?? $run;
        });
    }

    /**
     * @return array{
     *     matched_count: int,
     *     skipped_count: int,
     *     preview_items: list<array<string, mixed>>,
     * }
     */
    private function evaluateRule(AutomationRule $rule, ?User $actor, string $defaultItemStatus): array
    {
        $entityType = strtolower(trim((string) $rule->entity_type));
        if (! in_array($entityType, self::SUPPORTED_ENTITY_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported automation entity type: {$rule->entity_type}");
        }

        $scopeFilter = is_array($rule->scope_filter) ? $rule->scope_filter : [];
        if ($actor instanceof User && ! $this->scopeGuard->allowsAutomationScopeFilter($actor, $scopeFilter)) {
            throw new AccessDeniedHttpException('Insufficient data scope for automation rule.');
        }

        $conditionsConfig = is_array($rule->conditions) ? $rule->conditions : [];
        $conditionItems = $this->extractConditionItems($conditionsConfig);
        if ($conditionItems === []) {
            return [
                'matched_count' => 0,
                'skipped_count' => 0,
                'preview_items' => [],
            ];
        }

        $logic = $this->resolveLogic($conditionsConfig);
        $defaultLookback = $this->normalizeLookbackDays(
            $conditionsConfig['lookback_days'] ?? $conditionsConfig['window_days'] ?? 7,
        );
        $window = $this->normalizeAttributionWindow($conditionsConfig['attribution_window'] ?? '14d');

        $tenantId = (int) $rule->tenant_id;
        $tenantCurrency = strtoupper(trim((string) ($this->tenantContext->tenant()?->default_currency ?? $rule->tenant?->default_currency ?? 'USD')));
        $thresholds = $this->ruleValidator->resolveThresholds($tenantId);

        $distinctLookbacks = [$defaultLookback];
        foreach ($conditionItems as $cond) {
            $condLookback = $this->normalizeLookbackDays($cond['lookback_days'] ?? $cond['window_days'] ?? $defaultLookback);
            if (! in_array($condLookback, $distinctLookbacks, true)) {
                $distinctLookbacks[] = $condLookback;
            }
        }

        $cooledEntityKeys = $this->resolveCooledEntityKeys($rule, $entityType);
        $actions = is_array($rule->actions) ? array_values(array_filter($rule->actions, 'is_array')) : [];

        if ($entityType === 'search_term') {
            return $this->evaluateSearchTermRule(
                rule: $rule,
                actor: $actor,
                scopeFilter: $scopeFilter,
                conditionItems: $conditionItems,
                logic: $logic,
                defaultLookback: $defaultLookback,
                distinctLookbacks: $distinctLookbacks,
                window: $window,
                tenantId: $tenantId,
                tenantCurrency: $tenantCurrency,
                cooledEntityKeys: $cooledEntityKeys,
                actions: $actions,
                defaultItemStatus: $defaultItemStatus,
            );
        }

        $candidates = $this->loadCandidateModels($entityType, $tenantId, $scopeFilter, $actor);
        if ($candidates->isEmpty()) {
            return [
                'matched_count' => 0,
                'skipped_count' => 0,
                'preview_items' => [],
            ];
        }

        $entityIds = [];
        $entityAccountMap = [];
        foreach ($candidates as $candidate) {
            $id = (int) $candidate->getKey();
            $entityIds[] = $id;
            $entityAccountMap[$id] = (int) $candidate->getAttribute('ad_account_id');
        }

        $maxDate = $this->resolveMaxAvailableDate('ad_daily_metrics', $tenantId, $entityType);

        /** @var array<int, array<int, array<string, mixed>>> $metricsByLookback */
        $metricsByLookback = [];
        foreach ($distinctLookbacks as $lookbackDays) {
            $startDate = CarbonImmutable::parse($maxDate, 'UTC')
                ->subDays(max(0, $lookbackDays - 1))
                ->format('Y-m-d');

            $metricsByLookback[$lookbackDays] = $this->dataScopeResolver->withoutAdDataScope(
                fn (): array => $this->metricsAggregator->aggregateForEntities(
                    entityType: $entityType,
                    entityIds: $entityIds,
                    dateFrom: $startDate,
                    dateTo: $maxDate,
                    window: $window,
                    displayCurrency: $tenantCurrency,
                    entityAccountMap: $entityAccountMap,
                ),
            );
        }

        $defaultMetricsById = $metricsByLookback[$defaultLookback] ?? [];

        $previewItems = [];
        $matchedCount = 0;
        $skippedCount = 0;

        foreach ($candidates as $candidate) {
            $entityId = (int) $candidate->getKey();
            $entityDefaultMetrics = $defaultMetricsById[$entityId] ?? $this->emptyMetrics($tenantCurrency, $window);

            $evalResult = $this->evaluateConditionsForEntity(
                conditionItems: $conditionItems,
                logic: $logic,
                defaultLookback: $defaultLookback,
                metricsResolver: static fn (int $lookback): array => $metricsByLookback[$lookback][$entityId] ?? $entityDefaultMetrics,
            );

            if (! $evalResult['matched']) {
                continue;
            }

            $matchedCount++;
            $cooldownKey = "{$entityType}:{$entityId}";
            $isCooled = isset($cooledEntityKeys[$cooldownKey]);
            $metricSnapshot = $this->buildMetricSnapshot($entityDefaultMetrics);

            if ($isCooled) {
                $firstAction = $actions[0] ?? ['type' => 'pause'];
                $planned = $this->planEntityAction($entityType, $candidate, $firstAction, $thresholds, $tenantId);
                $skippedCount++;
                $previewItems[] = $this->buildPreviewItem(
                    entityType: $entityType,
                    entityId: $entityId,
                    entityName: $this->resolveEntityLabel($entityType, $candidate),
                    adAccountId: (int) $candidate->getAttribute('ad_account_id'),
                    adAccountName: $candidate->getRelationValue('adAccount')?->name,
                    campaignId: $entityType === 'campaign' ? $entityId : (int) $candidate->getAttribute('campaign_id'),
                    campaignName: $entityType === 'campaign'
                        ? $candidate->getAttribute('name')
                        : $candidate->getRelationValue('campaign')?->name,
                    action: (string) ($firstAction['type'] ?? 'pause'),
                    field: $planned['field'],
                    beforeValue: $planned['before_value'],
                    afterValue: $planned['before_value'],
                    status: 'skipped',
                    skipped: true,
                    cooldownSkipped: true,
                    reason: 'cooldown_active',
                    metrics: $metricSnapshot,
                    matchedConditions: $evalResult['matched_conditions'],
                );

                continue;
            }

            foreach ($actions as $actionSpec) {
                $planned = $this->planEntityAction($entityType, $candidate, $actionSpec, $thresholds, $tenantId);
                $itemSkipped = (bool) $planned['skipped'];
                if ($itemSkipped) {
                    $skippedCount++;
                }

                $previewItems[] = $this->buildPreviewItem(
                    entityType: $entityType,
                    entityId: $entityId,
                    entityName: $this->resolveEntityLabel($entityType, $candidate),
                    adAccountId: (int) $candidate->getAttribute('ad_account_id'),
                    adAccountName: $candidate->getRelationValue('adAccount')?->name,
                    campaignId: $entityType === 'campaign' ? $entityId : (int) $candidate->getAttribute('campaign_id'),
                    campaignName: $entityType === 'campaign'
                        ? $candidate->getAttribute('name')
                        : $candidate->getRelationValue('campaign')?->name,
                    action: (string) ($actionSpec['type'] ?? ''),
                    field: $planned['field'],
                    beforeValue: $planned['before_value'],
                    afterValue: $planned['after_value'],
                    status: $itemSkipped ? 'skipped' : $defaultItemStatus,
                    skipped: $itemSkipped,
                    cooldownSkipped: false,
                    reason: $planned['reason'],
                    metrics: $metricSnapshot,
                    matchedConditions: $evalResult['matched_conditions'],
                    extra: $planned['extra'],
                );
            }
        }

        return [
            'matched_count' => $matchedCount,
            'skipped_count' => $skippedCount,
            'preview_items' => $previewItems,
        ];
    }

    /**
     * @param  array<string, mixed>  $scopeFilter
     * @param  list<array<string, mixed>>  $conditionItems
     * @param  list<int>  $distinctLookbacks
     * @param  array<string, bool>  $cooledEntityKeys
     * @param  list<array<string, mixed>>  $actions
     * @return array{
     *     matched_count: int,
     *     skipped_count: int,
     *     preview_items: list<array<string, mixed>>,
     * }
     */
    private function evaluateSearchTermRule(
        AutomationRule $rule,
        ?User $actor,
        array $scopeFilter,
        array $conditionItems,
        string $logic,
        int $defaultLookback,
        array $distinctLookbacks,
        string $window,
        int $tenantId,
        string $tenantCurrency,
        array $cooledEntityKeys,
        array $actions,
        string $defaultItemStatus,
    ): array {
        $maxDate = $this->resolveMaxAvailableDate('ad_search_term_metrics', $tenantId, null);

        /** @var array<int, array<string, array<string, mixed>>> $rowsByLookback */
        $rowsByLookback = [];
        foreach ($distinctLookbacks as $lookbackDays) {
            $startDate = CarbonImmutable::parse($maxDate, 'UTC')
                ->subDays(max(0, $lookbackDays - 1))
                ->format('Y-m-d');

            $rowsByLookback[$lookbackDays] = $this->aggregateSearchTerms(
                tenantId: $tenantId,
                scopeFilter: $scopeFilter,
                actor: $actor,
                dateFrom: $startDate,
                dateTo: $maxDate,
                window: $window,
                targetCurrency: $tenantCurrency,
            );
        }

        $defaultCandidates = $rowsByLookback[$defaultLookback] ?? [];
        if ($defaultCandidates === []) {
            return [
                'matched_count' => 0,
                'skipped_count' => 0,
                'preview_items' => [],
            ];
        }

        $previewItems = [];
        $matchedCount = 0;
        $skippedCount = 0;

        foreach ($defaultCandidates as $key => $candidate) {
            $evalResult = $this->evaluateConditionsForEntity(
                conditionItems: $conditionItems,
                logic: $logic,
                defaultLookback: $defaultLookback,
                metricsResolver: static fn (int $lookback): array => $rowsByLookback[$lookback][$key]['metrics']
                    ?? $candidate['metrics'],
            );

            if (! $evalResult['matched']) {
                continue;
            }

            $matchedCount++;
            $entityId = (int) $candidate['entity_id'];
            $cooldownKey = "search_term:{$entityId}";
            $metricSnapshot = $this->buildMetricSnapshot($candidate['metrics']);

            if (isset($cooledEntityKeys[$cooldownKey])) {
                $firstAction = $actions[0] ?? ['type' => 'add_negative_keyword'];
                $skippedCount++;
                $previewItems[] = $this->buildPreviewItem(
                    entityType: 'search_term',
                    entityId: $entityId,
                    entityName: (string) $candidate['search_term'],
                    adAccountId: (int) $candidate['ad_account_id'],
                    adAccountName: $candidate['ad_account_name'],
                    campaignId: (int) $candidate['campaign_id'],
                    campaignName: $candidate['campaign_name'],
                    action: (string) ($firstAction['type'] ?? 'add_negative_keyword'),
                    field: 'negative_keyword',
                    beforeValue: (string) $candidate['harvested_status'],
                    afterValue: (string) $candidate['harvested_status'],
                    status: 'skipped',
                    skipped: true,
                    cooldownSkipped: true,
                    reason: 'cooldown_active',
                    metrics: $metricSnapshot,
                    matchedConditions: $evalResult['matched_conditions'],
                    extra: [
                        'ad_group_id' => (int) $candidate['ad_group_id'],
                        'search_term' => (string) $candidate['search_term'],
                    ],
                );

                continue;
            }

            foreach ($actions as $actionSpec) {
                $actionType = strtolower(trim((string) ($actionSpec['type'] ?? 'add_negative_keyword')));
                $matchType = strtolower(trim((string) ($actionSpec['match_type'] ?? 'negative_exact')));
                if (! in_array($matchType, ['negative_exact', 'negative_phrase'], true)) {
                    $matchType = 'negative_exact';
                }

                $level = strtolower(trim((string) ($actionSpec['level'] ?? 'ad_group')));
                if (! in_array($level, ['campaign', 'ad_group'], true)) {
                    $level = 'ad_group';
                }

                $targetAdGroupId = $level === 'ad_group' ? (int) $candidate['ad_group_id'] : null;

                $alreadyNegated = $this->isNegativeKeywordExisting(
                    tenantId: $tenantId,
                    campaignId: (int) $candidate['campaign_id'],
                    adGroupId: $targetAdGroupId,
                    keywordText: (string) $candidate['search_term'],
                    matchType: $matchType,
                ) || $candidate['harvested_status'] === 'negated';

                if ($actionType !== 'add_negative_keyword') {
                    $skippedCount++;
                    $previewItems[] = $this->buildPreviewItem(
                        entityType: 'search_term',
                        entityId: $entityId,
                        entityName: (string) $candidate['search_term'],
                        adAccountId: (int) $candidate['ad_account_id'],
                        adAccountName: $candidate['ad_account_name'],
                        campaignId: (int) $candidate['campaign_id'],
                        campaignName: $candidate['campaign_name'],
                        action: $actionType,
                        field: 'negative_keyword',
                        beforeValue: (string) $candidate['harvested_status'],
                        afterValue: (string) $candidate['harvested_status'],
                        status: 'skipped',
                        skipped: true,
                        cooldownSkipped: false,
                        reason: "unsupported_action_for_search_term:{$actionType}",
                        metrics: $metricSnapshot,
                        matchedConditions: $evalResult['matched_conditions'],
                        extra: [
                            'ad_group_id' => (int) $candidate['ad_group_id'],
                            'search_term' => (string) $candidate['search_term'],
                        ],
                    );

                    continue;
                }

                if ($alreadyNegated) {
                    $skippedCount++;
                    $previewItems[] = $this->buildPreviewItem(
                        entityType: 'search_term',
                        entityId: $entityId,
                        entityName: (string) $candidate['search_term'],
                        adAccountId: (int) $candidate['ad_account_id'],
                        adAccountName: $candidate['ad_account_name'],
                        campaignId: (int) $candidate['campaign_id'],
                        campaignName: $candidate['campaign_name'],
                        action: 'add_negative_keyword',
                        field: 'negative_keyword',
                        beforeValue: (string) $candidate['harvested_status'],
                        afterValue: 'negated',
                        status: 'skipped',
                        skipped: true,
                        cooldownSkipped: false,
                        reason: 'already_negated',
                        metrics: $metricSnapshot,
                        matchedConditions: $evalResult['matched_conditions'],
                        extra: [
                            'ad_group_id' => (int) $candidate['ad_group_id'],
                            'search_term' => (string) $candidate['search_term'],
                            'match_type' => $matchType,
                            'level' => $level,
                        ],
                    );

                    continue;
                }

                $previewItems[] = $this->buildPreviewItem(
                    entityType: 'search_term',
                    entityId: $entityId,
                    entityName: (string) $candidate['search_term'],
                    adAccountId: (int) $candidate['ad_account_id'],
                    adAccountName: $candidate['ad_account_name'],
                    campaignId: (int) $candidate['campaign_id'],
                    campaignName: $candidate['campaign_name'],
                    action: 'add_negative_keyword',
                    field: 'negative_keyword',
                    beforeValue: (string) $candidate['harvested_status'],
                    afterValue: "{$matchType} ({$level})",
                    status: $defaultItemStatus,
                    skipped: false,
                    cooldownSkipped: false,
                    reason: null,
                    metrics: $metricSnapshot,
                    matchedConditions: $evalResult['matched_conditions'],
                    extra: [
                        'ad_group_id' => (int) $candidate['ad_group_id'],
                        'search_term' => (string) $candidate['search_term'],
                        'match_type' => $matchType,
                        'level' => $level,
                    ],
                );
            }
        }

        return [
            'matched_count' => $matchedCount,
            'skipped_count' => $skippedCount,
            'preview_items' => $previewItems,
        ];
    }

    /**
     * @param  array<string, mixed>  $scopeFilter
     * @return EloquentCollection<int, Model>
     */
    private function loadCandidateModels(
        string $entityType,
        int $tenantId,
        array $scopeFilter,
        ?User $actor,
    ): EloquentCollection {
        $loader = function () use ($entityType, $tenantId, $scopeFilter): EloquentCollection {
            /** @var Builder<Model> $query */
            $query = match ($entityType) {
                'campaign' => AdCampaign::query()->with(['adAccount']),
                'ad_group' => AdGroup::query()->with(['adAccount', 'campaign']),
                'keyword' => AdKeyword::query()->with(['adAccount', 'campaign', 'adGroup']),
                'item' => AdItem::query()->with(['adAccount', 'campaign', 'adGroup']),
            };

            $query->where('tenant_id', $tenantId);
            $this->applyScopeFilterToModelQuery($query, $entityType, $scopeFilter);

            return $query->orderBy('id')->get();
        };

        /** @var EloquentCollection<int, Model> $models */
        $models = $this->dataScopeResolver->withoutAdDataScope($loader);

        if (! $actor instanceof User) {
            return $models;
        }

        return $models->filter(fn (Model $model): bool => $this->allowsModelForActor($actor, $entityType, $model))->values();
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $scopeFilter
     */
    private function applyScopeFilterToModelQuery(Builder $query, string $entityType, array $scopeFilter): void
    {
        $adAccountIds = $this->normalizePositiveIntList($scopeFilter['ad_account_ids'] ?? null);
        $campaignIds = $this->normalizePositiveIntList($scopeFilter['campaign_ids'] ?? null);
        $adGroupIds = $this->normalizePositiveIntList($scopeFilter['ad_group_ids'] ?? null);
        $storeIds = $this->normalizePositiveIntList($scopeFilter['store_ids'] ?? null);
        $platformIds = $this->normalizePositiveIntList($scopeFilter['platform_ids'] ?? null);
        $marketplaces = $this->normalizeUpperStringList($scopeFilter['marketplaces'] ?? null);
        $campaignTypes = $this->normalizeLowerStringList($scopeFilter['campaign_types'] ?? null);
        $statuses = $this->normalizeLowerStringList($scopeFilter['statuses'] ?? null);

        if ($adAccountIds !== []) {
            $query->whereIn('ad_account_id', $adAccountIds);
        }

        if ($campaignIds !== []) {
            $query->whereIn($entityType === 'campaign' ? 'id' : 'campaign_id', $campaignIds);
        }

        if ($adGroupIds !== []) {
            if ($entityType === 'ad_group') {
                $query->whereIn('id', $adGroupIds);
            } elseif ($entityType !== 'campaign') {
                $query->whereIn('ad_group_id', $adGroupIds);
            }
        }

        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        if ($platformIds !== []) {
            if ($entityType === 'campaign') {
                $query->whereIn('platform_id', $platformIds);
            } else {
                $query->whereHas('adAccount', static function (Builder $sub) use ($platformIds): void {
                    $sub->whereIn('platform_id', $platformIds);
                });
            }
        }

        if ($storeIds !== [] || $marketplaces !== []) {
            $query->whereHas('adAccount', static function (Builder $sub) use ($storeIds, $marketplaces): void {
                if ($storeIds !== []) {
                    $sub->whereIn('store_id', $storeIds);
                }
                if ($marketplaces !== []) {
                    $sub->whereIn('marketplace', $marketplaces);
                }
            });
        }

        if ($campaignTypes !== []) {
            if ($entityType === 'campaign') {
                $query->whereIn('campaign_type', $campaignTypes);
            } else {
                $query->whereHas('campaign', static function (Builder $sub) use ($campaignTypes): void {
                    $sub->whereIn('campaign_type', $campaignTypes);
                });
            }
        }
    }

    /**
     * @param  array<string, mixed>  $scopeFilter
     * @return array<string, array<string, mixed>>
     */
    private function aggregateSearchTerms(
        int $tenantId,
        array $scopeFilter,
        ?User $actor,
        string $dateFrom,
        string $dateTo,
        string $window,
        string $targetCurrency,
    ): array {
        $rows = $this->dataScopeResolver->withoutAdDataScope(function () use ($tenantId, $scopeFilter, $dateFrom, $dateTo, $window) {
            $query = AdSearchTermMetric::query()
                ->select([
                    'account_id',
                    'campaign_id',
                    'ad_group_id',
                    'search_term',
                    'source_type',
                    'currency',
                ])
                ->selectRaw('MIN(id) AS entity_id')
                ->selectRaw('MAX(harvested_status) AS harvested_status')
                ->selectRaw('SUM(impressions) AS impressions')
                ->selectRaw('SUM(clicks) AS clicks')
                ->selectRaw('SUM(spend) AS spend')
                ->selectRaw("SUM(sales_{$window}) AS sales")
                ->selectRaw("SUM(orders_{$window}) AS orders")
                ->where('tenant_id', $tenantId)
                ->whereBetween('metric_date', [$dateFrom, $dateTo])
                ->groupBy([
                    'account_id',
                    'campaign_id',
                    'ad_group_id',
                    'search_term',
                    'source_type',
                    'currency',
                ]);

            $adAccountIds = $this->normalizePositiveIntList($scopeFilter['ad_account_ids'] ?? null);
            $campaignIds = $this->normalizePositiveIntList($scopeFilter['campaign_ids'] ?? null);
            $adGroupIds = $this->normalizePositiveIntList($scopeFilter['ad_group_ids'] ?? null);
            $storeIds = $this->normalizePositiveIntList($scopeFilter['store_ids'] ?? null);
            $platformIds = $this->normalizePositiveIntList($scopeFilter['platform_ids'] ?? null);
            $marketplaces = $this->normalizeUpperStringList($scopeFilter['marketplaces'] ?? null);
            $campaignTypes = $this->normalizeLowerStringList($scopeFilter['campaign_types'] ?? null);
            $statuses = $this->normalizeLowerStringList($scopeFilter['statuses'] ?? null);

            if ($adAccountIds !== []) {
                $query->whereIn('account_id', $adAccountIds);
            }
            if ($campaignIds !== []) {
                $query->whereIn('campaign_id', $campaignIds);
            }
            if ($adGroupIds !== []) {
                $query->whereIn('ad_group_id', $adGroupIds);
            }

            if ($storeIds !== [] || $platformIds !== [] || $marketplaces !== []) {
                $query->whereHas('adAccount', static function (Builder $sub) use ($storeIds, $platformIds, $marketplaces): void {
                    if ($storeIds !== []) {
                        $sub->whereIn('store_id', $storeIds);
                    }
                    if ($platformIds !== []) {
                        $sub->whereIn('platform_id', $platformIds);
                    }
                    if ($marketplaces !== []) {
                        $sub->whereIn('marketplace', $marketplaces);
                    }
                });
            }

            $harvestedFilter = array_values(array_intersect($statuses, ['none', 'harvested', 'negated']));
            if ($harvestedFilter !== []) {
                $query->whereIn('harvested_status', $harvestedFilter);
            }

            $campaignStatusFilter = array_values(array_intersect($statuses, ['enabled', 'paused', 'scheduled', 'ended', 'proposal']));
            if ($campaignTypes !== [] || $campaignStatusFilter !== []) {
                $query->whereHas('campaign', static function (Builder $sub) use ($campaignTypes, $campaignStatusFilter): void {
                    if ($campaignTypes !== []) {
                        $sub->whereIn('campaign_type', $campaignTypes);
                    }
                    if ($campaignStatusFilter !== []) {
                        $sub->whereIn('status', $campaignStatusFilter);
                    }
                });
            }

            return $query->get();
        });

        if ($rows->isEmpty()) {
            return [];
        }

        $accountIds = $rows->pluck('account_id')->map(static fn (mixed $v): int => (int) $v)->unique()->values()->all();
        $campaignIds = $rows->pluck('campaign_id')->map(static fn (mixed $v): int => (int) $v)->unique()->values()->all();
        $adGroupIds = $rows->pluck('ad_group_id')->map(static fn (mixed $v): int => (int) $v)->unique()->values()->all();

        /** @var array<int, AdAccount> $accounts */
        $accounts = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdAccount::query()
                ->whereIn('id', $accountIds)
                ->get(['id', 'tenant_id', 'name', 'store_id', 'platform_id'])
                ->keyBy('id')
                ->all(),
        );

        /** @var array<int, AdCampaign> $campaigns */
        $campaigns = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdCampaign::query()
                ->whereIn('id', $campaignIds)
                ->get(['id', 'tenant_id', 'platform_id', 'ad_account_id', 'name'])
                ->keyBy('id')
                ->all(),
        );

        /** @var array<int, AdGroup> $adGroups */
        $adGroups = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdGroup::query()
                ->whereIn('id', $adGroupIds)
                ->get(['id', 'tenant_id', 'ad_account_id', 'campaign_id', 'name'])
                ->keyBy('id')
                ->all(),
        );

        $storeIds = array_values(array_unique(array_filter(
            array_map(static fn (AdAccount $acc): int => (int) $acc->store_id, $accounts),
            static fn (int $id): bool => $id > 0,
        )));

        $storeTotals = $this->aggregateStoreTotalSales($storeIds, $dateFrom, $dateTo, $targetCurrency, $tenantId);

        /** @var array<string, array<string, mixed>> $merged */
        $merged = [];

        foreach ($rows as $row) {
            $accountId = (int) $row->account_id;
            $campaignId = (int) $row->campaign_id;
            $adGroupId = (int) $row->ad_group_id;

            $adGroup = $adGroups[$adGroupId] ?? null;
            $campaign = $campaigns[$campaignId] ?? null;

            if ($actor instanceof User) {
                if ($adGroup instanceof AdGroup && ! $this->scopeGuard->allowsAdGroup($actor, $adGroup)) {
                    continue;
                }
                if (! $adGroup instanceof AdGroup && $campaign instanceof AdCampaign && ! $this->scopeGuard->allowsCampaign($actor, $campaign)) {
                    continue;
                }
            }

            $searchTerm = (string) $row->search_term;
            $key = "{$accountId}|{$campaignId}|{$adGroupId}|{$searchTerm}";
            $rowCurrency = strtoupper(trim((string) $row->currency));

            $convertedSpend = $this->convertCurrencyAmount((string) $row->spend, $rowCurrency, $targetCurrency, $tenantId, $dateTo, 2);
            $convertedSales = $this->convertCurrencyAmount((string) $row->sales, $rowCurrency, $targetCurrency, $tenantId, $dateTo, 2);

            if (! isset($merged[$key])) {
                $merged[$key] = [
                    'entity_id' => (int) $row->entity_id,
                    'ad_account_id' => $accountId,
                    'ad_account_name' => $accounts[$accountId]?->name,
                    'campaign_id' => $campaignId,
                    'campaign_name' => $campaign?->name,
                    'ad_group_id' => $adGroupId,
                    'search_term' => $searchTerm,
                    'harvested_status' => (string) $row->harvested_status,
                    'impressions' => 0,
                    'clicks' => 0,
                    'spend' => '0.00',
                    'sales' => '0.00',
                    'orders' => 0,
                ];
            } else {
                $merged[$key]['entity_id'] = min((int) $merged[$key]['entity_id'], (int) $row->entity_id);
            }

            $merged[$key]['impressions'] += (int) $row->impressions;
            $merged[$key]['clicks'] += (int) $row->clicks;
            $merged[$key]['orders'] += (int) $row->orders;
            $merged[$key]['spend'] = bcadd((string) $merged[$key]['spend'], $convertedSpend, 2);
            $merged[$key]['sales'] = bcadd((string) $merged[$key]['sales'], $convertedSales, 2);
        }

        foreach ($merged as $key => $entry) {
            $account = $accounts[$entry['ad_account_id']] ?? null;
            $storeId = $account instanceof AdAccount ? (int) $account->store_id : null;
            $storeSales = $storeId !== null ? ($storeTotals[$storeId] ?? null) : null;

            $computed = $this->metricsCalculator->computeWindowMetrics(
                [
                    'impressions' => $entry['impressions'],
                    'clicks' => $entry['clicks'],
                    'spend' => $entry['spend'],
                    "sales_{$window}" => $entry['sales'],
                    "orders_{$window}" => $entry['orders'],
                    "units_{$window}" => $entry['orders'],
                ],
                $window,
                $storeSales,
            );

            $merged[$key]['metrics'] = [
                ...$computed,
                'currency' => $targetCurrency,
                'window' => $window,
                'store_total_sales' => $storeSales,
            ];
        }

        return $merged;
    }

    /**
     * @param  list<array<string, mixed>>  $conditionItems
     * @param  callable(int): array<string, mixed>  $metricsResolver
     * @return array{matched: bool, matched_conditions: list<array<string, mixed>>}
     */
    private function evaluateConditionsForEntity(
        array $conditionItems,
        string $logic,
        int $defaultLookback,
        callable $metricsResolver,
    ): array {
        $results = [];
        $matchedConditions = [];

        foreach ($conditionItems as $item) {
            $metric = strtolower(trim((string) ($item['metric'] ?? '')));
            $operator = strtolower(trim((string) ($item['operator'] ?? '')));
            $thresholdRaw = $item['value'] ?? null;

            if ($metric === '' || $operator === '' || $thresholdRaw === null || $thresholdRaw === '') {
                $results[] = false;

                continue;
            }

            $lookback = $this->normalizeLookbackDays($item['lookback_days'] ?? $item['window_days'] ?? $defaultLookback);
            $metrics = $metricsResolver($lookback);

            if (! array_key_exists($metric, $metrics)) {
                $results[] = false;

                continue;
            }

            $actualRaw = $metrics[$metric];
            $passed = $this->compareBc($actualRaw, $operator, $thresholdRaw);
            $results[] = $passed;

            if ($passed) {
                $matchedConditions[] = [
                    'metric' => $metric,
                    'operator' => $operator,
                    'threshold' => is_numeric($thresholdRaw) ? (string) $thresholdRaw : $thresholdRaw,
                    'actual' => is_scalar($actualRaw) ? (string) $actualRaw : null,
                    'lookback_days' => $lookback,
                ];
            }
        }

        if ($results === []) {
            return ['matched' => false, 'matched_conditions' => []];
        }

        $matched = $logic === 'or'
            ? in_array(true, $results, true)
            : ! in_array(false, $results, true);

        return [
            'matched' => $matched,
            'matched_conditions' => $matched ? $matchedConditions : [],
        ];
    }

    private function compareBc(mixed $actualRaw, string $operator, mixed $thresholdRaw): bool
    {
        try {
            $actual = $this->metricsCalculator->normalizeDecimal(
                is_numeric($actualRaw) ? $actualRaw : (string) $actualRaw,
                6,
            );
            $target = $this->metricsCalculator->normalizeDecimal(
                is_numeric($thresholdRaw) ? $thresholdRaw : (string) $thresholdRaw,
                6,
            );
        } catch (InvalidArgumentException) {
            return false;
        }

        $cmp = bccomp($actual, $target, 6);

        return match ($operator) {
            'gt', '>' => $cmp > 0,
            'gte', '>=' => $cmp >= 0,
            'lt', '<' => $cmp < 0,
            'lte', '<=' => $cmp <= 0,
            'eq', '==', '=' => $cmp === 0,
            'neq', '!=' => $cmp !== 0,
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $actionSpec
     * @param  array<string, string>  $thresholds
     * @return array{
     *     field: ?string,
     *     before_value: string|int|float|bool|null,
     *     after_value: string|int|float|bool|null,
     *     skipped: bool,
     *     reason: ?string,
     *     extra: array<string, mixed>,
     * }
     */
    private function planEntityAction(
        string $entityType,
        Model $entity,
        array $actionSpec,
        array $thresholds,
        int $tenantId,
    ): array {
        $actionType = strtolower(trim((string) ($actionSpec['type'] ?? '')));

        if ($actionType === 'pause') {
            $currentStatus = (string) $entity->getAttribute('status');
            $alreadyPaused = $currentStatus === 'paused';

            return [
                'field' => 'status',
                'before_value' => $currentStatus,
                'after_value' => 'paused',
                'skipped' => $alreadyPaused,
                'reason' => $alreadyPaused ? 'already_paused' : null,
                'extra' => [],
            ];
        }

        if ($actionType === 'enable') {
            $currentStatus = (string) $entity->getAttribute('status');
            $alreadyEnabled = $currentStatus === 'enabled';

            return [
                'field' => 'status',
                'before_value' => $currentStatus,
                'after_value' => 'enabled',
                'skipped' => $alreadyEnabled,
                'reason' => $alreadyEnabled ? 'already_enabled' : null,
                'extra' => [],
            ];
        }

        if (in_array($actionType, ['adjust_budget_pct', 'set_budget'], true)) {
            if (! $entity instanceof AdCampaign) {
                return [
                    'field' => 'daily_budget',
                    'before_value' => null,
                    'after_value' => null,
                    'skipped' => true,
                    'reason' => "action_not_supported_for_{$entityType}",
                    'extra' => [],
                ];
            }

            $currentBudget = $this->metricsCalculator->normalizeDecimal((string) $entity->daily_budget, 2);
            $rawInput = $actionSpec['value'] ?? null;
            if (! is_numeric($rawInput)) {
                return [
                    'field' => 'daily_budget',
                    'before_value' => $currentBudget,
                    'after_value' => $currentBudget,
                    'skipped' => true,
                    'reason' => 'invalid_action_value',
                    'extra' => [],
                ];
            }

            $normalizedInput = $this->metricsCalculator->normalizeDecimal($rawInput, 4);
            $rawTarget = $actionType === 'adjust_budget_pct'
                ? $this->metricsCalculator->roundHalfUp(
                    bcmul($currentBudget, bcadd('1', bcdiv($normalizedInput, '100', 8), 8), 8),
                    2,
                )
                : $this->metricsCalculator->roundHalfUp($normalizedInput, 2);

            $minDaily = $this->resolveMinDailyBudget($entity->campaign_type, $thresholds);
            $floor = $minDaily;
            if (isset($actionSpec['min_value']) && is_numeric($actionSpec['min_value'])) {
                $actionMin = $this->metricsCalculator->normalizeDecimal($actionSpec['min_value'], 2);
                if (bccomp($actionMin, $floor, 2) > 0) {
                    $floor = $actionMin;
                }
            }

            $clampedTarget = bccomp($rawTarget, $floor, 2) < 0 ? $floor : $rawTarget;

            if (isset($actionSpec['max_value']) && is_numeric($actionSpec['max_value'])) {
                $actionMax = $this->metricsCalculator->normalizeDecimal($actionSpec['max_value'], 2);
                if (bccomp($actionMax, $floor, 2) >= 0 && bccomp($clampedTarget, $actionMax, 2) > 0) {
                    $clampedTarget = $actionMax;
                }
            }

            if ($entity->total_budget !== null) {
                $totalBudget = $this->metricsCalculator->normalizeDecimal((string) $entity->total_budget, 2);
                if (bccomp($clampedTarget, $totalBudget, 2) > 0 && bccomp($totalBudget, $floor, 2) >= 0) {
                    $clampedTarget = $totalBudget;
                }
            }

            $budgetErrors = $this->ruleValidator->validateCampaignBudgets(
                campaignType: $entity->campaign_type,
                dailyBudget: $clampedTarget,
                totalBudget: $entity->total_budget !== null ? (string) $entity->total_budget : null,
                tenantId: $tenantId,
            );

            if ($budgetErrors !== []) {
                return [
                    'field' => 'daily_budget',
                    'before_value' => $currentBudget,
                    'after_value' => $clampedTarget,
                    'skipped' => true,
                    'reason' => $budgetErrors[0],
                    'extra' => [],
                ];
            }

            $unchanged = bccomp($clampedTarget, $currentBudget, 2) === 0;

            return [
                'field' => 'daily_budget',
                'before_value' => $currentBudget,
                'after_value' => $clampedTarget,
                'skipped' => $unchanged,
                'reason' => $unchanged ? 'no_value_change' : null,
                'extra' => [],
            ];
        }

        if (in_array($actionType, ['adjust_bid_pct', 'set_bid'], true)) {
            if (! in_array($entityType, ['ad_group', 'keyword', 'item'], true)) {
                return [
                    'field' => 'bid',
                    'before_value' => null,
                    'after_value' => null,
                    'skipped' => true,
                    'reason' => "action_not_supported_for_{$entityType}",
                    'extra' => [],
                ];
            }

            $field = $entityType === 'ad_group' ? 'default_bid' : 'bid';
            $campaign = $entity->getRelationValue('campaign');
            if (! $campaign instanceof AdCampaign) {
                return [
                    'field' => $field,
                    'before_value' => null,
                    'after_value' => null,
                    'skipped' => true,
                    'reason' => 'parent_campaign_not_found',
                    'extra' => [],
                ];
            }

            $currentRaw = $entity->getAttribute($field);
            if ($currentRaw === null && $entity instanceof AdItem) {
                $adGroup = $entity->getRelationValue('adGroup');
                $currentRaw = $adGroup instanceof AdGroup ? $adGroup->default_bid : '0.0000';
            }

            $currentBid = $this->metricsCalculator->normalizeDecimal((string) ($currentRaw ?? '0.0000'), 4);
            $rawInput = $actionSpec['value'] ?? null;
            if (! is_numeric($rawInput)) {
                return [
                    'field' => $field,
                    'before_value' => $currentBid,
                    'after_value' => $currentBid,
                    'skipped' => true,
                    'reason' => 'invalid_action_value',
                    'extra' => [],
                ];
            }

            $normalizedInput = $this->metricsCalculator->normalizeDecimal($rawInput, 4);
            $rawTarget = $actionType === 'adjust_bid_pct'
                ? $this->metricsCalculator->roundHalfUp(
                    bcmul($currentBid, bcadd('1', bcdiv($normalizedInput, '100', 8), 8), 10),
                    4,
                )
                : $this->metricsCalculator->roundHalfUp($normalizedInput, 4);

            $minBid = $this->resolveMinBid($campaign->campaign_type, $campaign->targeting_type, $thresholds);
            $floor = $minBid;
            if (isset($actionSpec['min_value']) && is_numeric($actionSpec['min_value'])) {
                $actionMin = $this->metricsCalculator->normalizeDecimal($actionSpec['min_value'], 4);
                if (bccomp($actionMin, $floor, 4) > 0) {
                    $floor = $actionMin;
                }
            }

            $clampedTarget = bccomp($rawTarget, $floor, 4) < 0 ? $floor : $rawTarget;

            if (isset($actionSpec['max_value']) && is_numeric($actionSpec['max_value'])) {
                $actionMax = $this->metricsCalculator->normalizeDecimal($actionSpec['max_value'], 4);
                if (bccomp($actionMax, $floor, 4) >= 0 && bccomp($clampedTarget, $actionMax, 4) > 0) {
                    $clampedTarget = $actionMax;
                }
            }

            $bidErrors = $this->ruleValidator->validateBid(
                campaignType: $campaign->campaign_type,
                targetingType: $campaign->targeting_type,
                bid: $clampedTarget,
                tenantId: $tenantId,
            );

            if ($bidErrors !== []) {
                return [
                    'field' => $field,
                    'before_value' => $currentBid,
                    'after_value' => $clampedTarget,
                    'skipped' => true,
                    'reason' => $bidErrors[0],
                    'extra' => [],
                ];
            }

            $unchanged = bccomp($clampedTarget, $currentBid, 4) === 0;

            return [
                'field' => $field,
                'before_value' => $currentBid,
                'after_value' => $clampedTarget,
                'skipped' => $unchanged,
                'reason' => $unchanged ? 'no_value_change' : null,
                'extra' => [],
            ];
        }

        return [
            'field' => null,
            'before_value' => null,
            'after_value' => null,
            'skipped' => true,
            'reason' => "unsupported_action:{$actionType}",
            'extra' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function executePreviewItem(
        AutomationRuleRun $run,
        AutomationRule $rule,
        array $item,
        int $index,
        int $tenantId,
        ?User $effectiveActor,
    ): array {
        $entityType = strtolower(trim((string) ($item['entity_type'] ?? $rule->entity_type)));
        $entityId = (int) ($item['entity_id'] ?? 0);
        $actionType = strtolower(trim((string) ($item['action'] ?? '')));
        $idempotencyKey = sprintf('rule-run:%d:item:%d:%s:%d', $run->id, $index, $entityType, $entityId);

        if ($entityType === 'search_term' && $actionType === 'add_negative_keyword') {
            return $this->executeNegativeKeywordItem($run, $rule, $item, $idempotencyKey, $tenantId, $effectiveActor);
        }

        $modelClass = match ($entityType) {
            'campaign' => AdCampaign::class,
            'ad_group' => AdGroup::class,
            'keyword' => AdKeyword::class,
            'item' => AdItem::class,
            default => null,
        };

        if ($modelClass === null || $entityId <= 0) {
            return [
                ...$item,
                'status' => 'failed',
                'error' => "Unsupported entity '{$entityType}' or invalid entity ID.",
            ];
        }

        /** @var Model|null $entity */
        $entity = $modelClass::query()->where('tenant_id', $tenantId)->find($entityId);
        if (! $entity instanceof Model) {
            return [
                ...$item,
                'status' => 'failed',
                'error' => "Target {$entityType} #{$entityId} not found.",
            ];
        }

        if ($effectiveActor instanceof User && ! $this->allowsModelForActor($effectiveActor, $entityType, $entity)) {
            return [
                ...$item,
                'status' => 'failed',
                'error' => 'Insufficient data scope for target entity.',
            ];
        }

        $field = (string) ($item['field'] ?? ($actionType === 'pause' || $actionType === 'enable' ? 'status' : ''));
        $afterValue = $item['after_value'] ?? null;

        if ($field === '' || $afterValue === null) {
            return [
                ...$item,
                'status' => 'failed',
                'error' => 'Missing field or target after_value in preview item.',
            ];
        }

        $updates = [$field => $afterValue];
        if ($entity instanceof AdItem && $field === 'status') {
            $updates['paused_by_guard'] = false;
        }

        $adAccountId = (int) $entity->getAttribute('ad_account_id');
        $before = $entity->toArray();

        try {
            $syncResult = $this->adapter->syncEntity(
                entityType: $entityType,
                adAccountId: $adAccountId,
                payload: [
                    'id' => $entityId,
                    'entity_type' => $entityType,
                    'external_id' => $entity->getAttribute('external_id'),
                    'status' => $field === 'status' ? $afterValue : $entity->getAttribute('status'),
                    'changes' => $updates,
                ],
                idempotencyKey: $idempotencyKey,
            );

            $syncUpdates = [
                ...$updates,
                'sync_state' => 'synced',
                'sync_error' => null,
            ];

            if (in_array('last_synced_at', $entity->getFillable(), true)) {
                $syncUpdates['last_synced_at'] = Carbon::now('UTC');
            }

            $entity->forceFill($syncUpdates)->save();
            $fresh = $entity->fresh() ?? $entity;

            $this->auditLogger->log(
                module: 'automation',
                action: 'automation_rule_execute',
                auditableType: $entity::class,
                auditableId: $entity->getKey(),
                before: $before,
                after: $fresh->toArray(),
                actorType: 'rule',
                executionStatus: 'success',
                apiLatencyMs: $syncResult->latencyMs,
                tenantId: $tenantId,
                actor: $effectiveActor,
            );

            $entityLabel = $this->resolveEntityLabel($entityType, $fresh);
            $this->annotationRecorder->record(
                accountId: $adAccountId,
                entityType: $entityType,
                entityId: $entityId,
                eventType: 'rule_executed',
                title: Str::limit(sprintf('Rule "%s": %s on %s "%s"', $rule->name, $actionType, $entityType, $entityLabel), 250, ''),
                detail: [
                    'rule_id' => (int) $rule->id,
                    'rule_run_id' => (int) $run->id,
                    'action' => $actionType,
                    'field' => $field,
                    'before' => $item['before_value'] ?? null,
                    'after' => $afterValue,
                ],
                actorName: 'Automation Rule Engine',
                tenantId: $tenantId,
            );

            return [
                ...$item,
                'status' => 'executed',
                'error' => null,
            ];
        } catch (PlatformRateLimitException|PlatformSyncException $e) {
            $entity->forceFill([
                'sync_state' => 'failed',
                'sync_error' => Str::limit($e->getMessage(), 490),
            ])->save();

            $fresh = $entity->fresh() ?? $entity;

            $this->auditLogger->log(
                module: 'automation',
                action: 'automation_rule_execute',
                auditableType: $entity::class,
                auditableId: $entity->getKey(),
                before: $before,
                after: $fresh->toArray(),
                actorType: 'rule',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: $tenantId,
                actor: $effectiveActor,
            );

            return [
                ...$item,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function executeNegativeKeywordItem(
        AutomationRuleRun $run,
        AutomationRule $rule,
        array $item,
        string $idempotencyKey,
        int $tenantId,
        ?User $effectiveActor,
    ): array {
        $searchTerm = trim((string) ($item['search_term'] ?? $item['entity_name'] ?? ''));
        $campaignId = (int) ($item['campaign_id'] ?? 0);
        $sourceAdGroupId = isset($item['ad_group_id']) && is_numeric($item['ad_group_id']) ? (int) $item['ad_group_id'] : null;
        $adAccountId = (int) ($item['ad_account_id'] ?? 0);
        $level = strtolower(trim((string) ($item['level'] ?? ($sourceAdGroupId !== null ? 'ad_group' : 'campaign'))));
        $matchType = strtolower(trim((string) ($item['match_type'] ?? 'negative_exact')));

        if (! in_array($matchType, ['negative_exact', 'negative_phrase'], true)) {
            $matchType = 'negative_exact';
        }
        if (! in_array($level, ['campaign', 'ad_group'], true)) {
            $level = 'ad_group';
        }

        if ($searchTerm === '' || $campaignId <= 0) {
            return [
                ...$item,
                'status' => 'failed',
                'error' => 'Missing search_term or campaign_id for negative keyword creation.',
            ];
        }

        $campaign = AdCampaign::query()->where('tenant_id', $tenantId)->find($campaignId);
        if (! $campaign instanceof AdCampaign) {
            return [
                ...$item,
                'status' => 'failed',
                'error' => "Target campaign #{$campaignId} not found.",
            ];
        }

        if ($adAccountId <= 0) {
            $adAccountId = (int) $campaign->ad_account_id;
        }

        $targetAdGroupId = $level === 'ad_group' ? $sourceAdGroupId : null;
        if ($targetAdGroupId !== null) {
            $adGroup = AdGroup::query()->where('tenant_id', $tenantId)->find($targetAdGroupId);
            if (! $adGroup instanceof AdGroup) {
                return [
                    ...$item,
                    'status' => 'failed',
                    'error' => "Target ad group #{$targetAdGroupId} not found.",
                ];
            }
            if ($effectiveActor instanceof User && ! $this->scopeGuard->allowsAdGroup($effectiveActor, $adGroup)) {
                return [
                    ...$item,
                    'status' => 'failed',
                    'error' => 'Insufficient data scope for target ad group.',
                ];
            }
        } elseif ($effectiveActor instanceof User && ! $this->scopeGuard->allowsCampaign($effectiveActor, $campaign)) {
            return [
                ...$item,
                'status' => 'failed',
                'error' => 'Insufficient data scope for target campaign.',
            ];
        }

        if ($this->isNegativeKeywordExisting($tenantId, $campaignId, $targetAdGroupId, $searchTerm, $matchType)) {
            return [
                ...$item,
                'status' => 'skipped',
                'skipped' => true,
                'reason' => 'already_negated',
            ];
        }

        /** @var AdNegativeKeyword $negModel */
        $negModel = AdNegativeKeyword::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => $adAccountId,
            'campaign_id' => $campaignId,
            'ad_group_id' => $targetAdGroupId,
            'external_id' => sprintf('WM-NGK-%s', strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12))),
            'keyword_text' => Str::limit($searchTerm, 255, ''),
            'match_type' => $matchType,
            'status' => 'enabled',
            'sync_state' => 'pending',
            'sync_error' => null,
        ]);

        try {
            $syncResult = $this->adapter->syncEntity(
                entityType: 'negative_keyword',
                adAccountId: $adAccountId,
                payload: [
                    'id' => (int) $negModel->id,
                    'external_id' => $negModel->external_id,
                    'keyword_text' => $negModel->keyword_text,
                    'match_type' => $negModel->match_type,
                ],
                idempotencyKey: $idempotencyKey,
            );

            $negModel->forceFill(['sync_state' => 'synced', 'sync_error' => null])->save();
            $fresh = $negModel->fresh() ?? $negModel;

            $metricUpdate = AdSearchTermMetric::query()
                ->where('tenant_id', $tenantId)
                ->where('search_term', $searchTerm);
            if ($sourceAdGroupId !== null && $level === 'ad_group') {
                $metricUpdate->where('ad_group_id', $sourceAdGroupId);
            } else {
                $metricUpdate->where('campaign_id', $campaignId);
            }
            $metricUpdate->update(['harvested_status' => 'negated']);

            $this->auditLogger->log(
                module: 'automation',
                action: 'automation_rule_execute',
                auditableType: AdNegativeKeyword::class,
                auditableId: $negModel->id,
                after: $fresh->toArray(),
                actorType: 'rule',
                executionStatus: 'success',
                apiLatencyMs: $syncResult->latencyMs,
                tenantId: $tenantId,
                actor: $effectiveActor,
            );

            $this->annotationRecorder->record(
                accountId: $adAccountId,
                entityType: 'negative_keyword',
                entityId: $negModel->id,
                eventType: 'rule_executed',
                title: Str::limit(sprintf('Rule "%s": negated search term "%s" (%s)', $rule->name, $searchTerm, $matchType), 250, ''),
                detail: [
                    'rule_id' => (int) $rule->id,
                    'rule_run_id' => (int) $run->id,
                    'search_term' => $searchTerm,
                    'campaign_id' => $campaignId,
                    'ad_group_id' => $targetAdGroupId,
                    'match_type' => $matchType,
                ],
                actorName: 'Automation Rule Engine',
                tenantId: $tenantId,
            );

            return [
                ...$item,
                'status' => 'executed',
                'negative_keyword_id' => (int) $negModel->id,
                'error' => null,
            ];
        } catch (PlatformRateLimitException|PlatformSyncException $e) {
            $negModel->forceFill([
                'sync_state' => 'failed',
                'sync_error' => Str::limit($e->getMessage(), 490),
            ])->save();

            $this->auditLogger->log(
                module: 'automation',
                action: 'automation_rule_execute',
                auditableType: AdNegativeKeyword::class,
                auditableId: $negModel->id,
                after: ($negModel->fresh() ?? $negModel)->toArray(),
                actorType: 'rule',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: $tenantId,
                actor: $effectiveActor,
            );

            return [
                ...$item,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, bool>
     */
    private function resolveCooledEntityKeys(AutomationRule $rule, string $entityType): array
    {
        $cooldownHours = (int) $rule->cooldown_hours;
        if ($cooldownHours <= 0) {
            return [];
        }

        $cutoff = Carbon::now('UTC')->subHours($cooldownHours);

        $recentRuns = AutomationRuleRun::query()
            ->where('tenant_id', (int) $rule->tenant_id)
            ->where('rule_id', (int) $rule->id)
            ->whereIn('status', ['completed', 'partial_failed'])
            ->whereNotNull('finished_at')
            ->where('finished_at', '>=', $cutoff)
            ->get(['id', 'preview_items']);

        $cooled = [];
        foreach ($recentRuns as $recentRun) {
            $items = is_array($recentRun->preview_items) ? $recentRun->preview_items : [];
            foreach ($items as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                if (($entry['status'] ?? null) !== 'executed') {
                    continue;
                }
                $entryType = strtolower(trim((string) ($entry['entity_type'] ?? $entityType)));
                $entryId = (int) ($entry['entity_id'] ?? 0);
                if ($entryId > 0) {
                    $cooled["{$entryType}:{$entryId}"] = true;
                }
            }
        }

        return $cooled;
    }

    private function allowsModelForActor(User $actor, string $entityType, Model $model): bool
    {
        return match ($entityType) {
            'campaign' => $model instanceof AdCampaign && $this->scopeGuard->allowsCampaign($actor, $model),
            'ad_group' => $model instanceof AdGroup && $this->scopeGuard->allowsAdGroup($actor, $model),
            'keyword' => $model instanceof AdKeyword && $this->scopeGuard->allowsAdKeyword($actor, $model),
            'item' => $model instanceof AdItem && $this->scopeGuard->allowsAdItem($actor, $model),
            default => false,
        };
    }

    private function resolveEntityLabel(string $entityType, Model $entity): string
    {
        return match ($entityType) {
            'keyword' => (string) ($entity->getAttribute('keyword_text') ?? "#{$entity->getKey()}"),
            'item' => (string) ($entity->getAttribute('title') ?? $entity->getAttribute('sku') ?? "#{$entity->getKey()}"),
            default => (string) ($entity->getAttribute('name') ?? $entity->getAttribute('external_id') ?? "#{$entity->getKey()}"),
        };
    }

    private function isNegativeKeywordExisting(
        int $tenantId,
        int $campaignId,
        ?int $adGroupId,
        string $keywordText,
        string $matchType,
    ): bool {
        $query = AdNegativeKeyword::query()
            ->where('tenant_id', $tenantId)
            ->where('campaign_id', $campaignId)
            ->where('keyword_text', $keywordText)
            ->where('match_type', $matchType);

        if ($adGroupId === null) {
            $query->whereNull('ad_group_id');
        } else {
            $query->where('ad_group_id', $adGroupId);
        }

        return $query->exists();
    }

    /**
     * @param  array<string, string>  $thresholds
     */
    private function resolveMinDailyBudget(string $campaignType, array $thresholds): string
    {
        $normalized = strtolower(trim($campaignType));
        $raw = match ($normalized) {
            'sp', 'sponsored_products' => $thresholds['sp_min_daily_budget'] ?? '10.00',
            'sb', 'sponsored_brands' => $thresholds['sb_min_daily_budget'] ?? '50.00',
            'sv', 'sponsored_videos' => $thresholds['sv_min_daily_budget'] ?? $thresholds['sb_min_daily_budget'] ?? '50.00',
            'dss' => '1.00',
            default => '10.00',
        };

        return $this->metricsCalculator->normalizeDecimal($raw, 2);
    }

    /**
     * @param  array<string, string>  $thresholds
     */
    private function resolveMinBid(string $campaignType, string $targetingType, array $thresholds): string
    {
        $normalizedType = strtolower(trim($campaignType));
        $normalizedTargeting = strtolower(trim($targetingType));

        $raw = match ($normalizedType) {
            'sp', 'sponsored_products' => $normalizedTargeting === 'auto'
                ? ($thresholds['sp_auto_min_bid'] ?? '0.2000')
                : ($thresholds['sp_manual_min_bid'] ?? '0.3000'),
            'sb', 'sponsored_brands' => $thresholds['sb_min_bid'] ?? '0.5000',
            'sv', 'sponsored_videos' => $thresholds['sv_min_bid'] ?? '0.5000',
            'dss' => '0.0100',
            default => '0.3000',
        };

        return $this->metricsCalculator->normalizeDecimal($raw, 4);
    }

    private function resolveMaxAvailableDate(string $table, int $tenantId, ?string $entityType): string
    {
        $query = DB::table($table)->where('tenant_id', $tenantId);
        if ($table === 'ad_daily_metrics' && $entityType !== null && $entityType !== '') {
            $query->where('entity_type', $entityType);
        }

        $maxDate = $query->max('metric_date');
        if (is_string($maxDate) && trim($maxDate) !== '') {
            return CarbonImmutable::parse(trim($maxDate), 'UTC')->format('Y-m-d');
        }

        return CarbonImmutable::now('UTC')->format('Y-m-d');
    }

    /**
     * @param  list<int>  $storeIds
     * @return array<int, string>
     */
    private function aggregateStoreTotalSales(
        array $storeIds,
        string $dateFrom,
        string $dateTo,
        string $targetCurrency,
        int $tenantId,
    ): array {
        if ($storeIds === []) {
            return [];
        }

        $rows = $this->dataScopeResolver->withoutAdDataScope(
            static fn () => StoreDailySale::query()
                ->select(['store_id', 'currency'])
                ->selectRaw('SUM(total_sales) AS total_sales')
                ->whereIn('store_id', $storeIds)
                ->whereBetween('metric_date', [$dateFrom, $dateTo])
                ->groupBy(['store_id', 'currency'])
                ->get(),
        );

        /** @var array<int, string> $totals */
        $totals = [];
        foreach ($rows as $row) {
            $storeId = (int) $row->store_id;
            $converted = $this->convertCurrencyAmount(
                (string) $row->total_sales,
                strtoupper(trim((string) $row->currency)),
                $targetCurrency,
                $tenantId,
                $dateTo,
                2,
            );
            $totals[$storeId] = isset($totals[$storeId])
                ? bcadd($totals[$storeId], $converted, 2)
                : $converted;
        }

        return $totals;
    }

    private function convertCurrencyAmount(
        string $amount,
        string $fromCurrency,
        string $toCurrency,
        ?int $tenantId,
        string $asOfDate,
        int $scale,
    ): string {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === $to) {
            return $this->metricsCalculator->normalizeDecimal($amount, $scale);
        }

        foreach ([$asOfDate, null, '2099-12-31'] as $candidateDate) {
            try {
                return $this->currencyConverter->convert($amount, $from, $to, $tenantId, $candidateDate, $scale);
            } catch (RuntimeException) {
                // Fall back to latest available rate or USD pivot
            }
        }

        if ($from !== 'USD' && $to !== 'USD') {
            $usdAmount = $this->convertCurrencyAmount($amount, $from, 'USD', $tenantId, $asOfDate, $scale + 4);

            return $this->convertCurrencyAmount($usdAmount, 'USD', $to, $tenantId, $asOfDate, $scale);
        }

        throw new RuntimeException(sprintf('Exchange rate not found for %s -> %s.', $from, $to));
    }

    /**
     * @param  array<string, mixed>  $conditionsConfig
     * @return list<array<string, mixed>>
     */
    private function extractConditionItems(array $conditionsConfig): array
    {
        $raw = $conditionsConfig['items'] ?? $conditionsConfig['conditions'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $conditionsConfig
     */
    private function resolveLogic(array $conditionsConfig): string
    {
        $raw = strtolower(trim((string) ($conditionsConfig['logic'] ?? $conditionsConfig['match'] ?? 'and')));

        return in_array($raw, ['or', 'any'], true) ? 'or' : 'and';
    }

    private function normalizeLookbackDays(mixed $raw): int
    {
        $days = is_numeric($raw) ? (int) $raw : 7;

        return max(1, min(90, $days));
    }

    private function normalizeAttributionWindow(mixed $raw): string
    {
        if (is_string($raw)) {
            $normalized = strtolower(trim($raw));
            if (in_array($normalized, self::SUPPORTED_WINDOWS, true)) {
                return $normalized;
            }
        }

        return '14d';
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyMetrics(string $currency, string $window): array
    {
        return [
            ...$this->metricsCalculator->computeWindowMetrics([], $window, null),
            'currency' => $currency,
            'window' => $window,
            'store_total_sales' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<string, string|int|null>
     */
    private function buildMetricSnapshot(array $metrics): array
    {
        return [
            'spend' => isset($metrics['spend']) ? (string) $metrics['spend'] : '0.00',
            'sales' => isset($metrics['sales']) ? (string) $metrics['sales'] : '0.00',
            'roas' => isset($metrics['roas']) ? (string) $metrics['roas'] : '0.0000',
            'acos' => isset($metrics['acos']) ? (string) $metrics['acos'] : '0.00',
            'cpc' => isset($metrics['cpc']) ? (string) $metrics['cpc'] : '0.0000',
            'ctr' => isset($metrics['ctr']) ? (string) $metrics['ctr'] : '0.00',
            'cvr' => isset($metrics['cvr']) ? (string) $metrics['cvr'] : '0.00',
            'clicks' => (int) ($metrics['clicks'] ?? 0),
            'impressions' => (int) ($metrics['impressions'] ?? 0),
            'orders' => (int) ($metrics['orders'] ?? 0),
        ];
    }

    /**
     * @param  array<string, string|int|null>  $metrics
     * @param  list<array<string, mixed>>  $matchedConditions
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function buildPreviewItem(
        string $entityType,
        int $entityId,
        string $entityName,
        int $adAccountId,
        ?string $adAccountName,
        ?int $campaignId,
        ?string $campaignName,
        string $action,
        ?string $field,
        string|int|float|bool|null $beforeValue,
        string|int|float|bool|null $afterValue,
        string $status,
        bool $skipped,
        bool $cooldownSkipped,
        ?string $reason,
        array $metrics,
        array $matchedConditions,
        array $extra = [],
    ): array {
        return [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'entity_name' => $entityName,
            'label' => $entityName,
            'ad_account_id' => $adAccountId,
            'ad_account_name' => $adAccountName,
            'campaign_id' => $campaignId,
            'campaign_name' => $campaignName,
            'action' => $action,
            'field' => $field,
            'before_value' => $beforeValue,
            'after_value' => $afterValue,
            'status' => $status,
            'skipped' => $skipped,
            'cooldown_skipped' => $cooldownSkipped,
            'reason' => $reason,
            'metrics' => $metrics,
            'matched_conditions' => $matchedConditions,
            ...$extra,
        ];
    }

    /**
     * @return list<int>
     */
    private function normalizePositiveIntList(mixed $raw): array
    {
        if (is_numeric($raw) && (int) $raw > 0) {
            return [(int) $raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $ids = array_values(array_unique(array_map(
            static fn (mixed $v): int => (int) $v,
            array_filter($raw, static fn (mixed $v): bool => is_numeric($v) && (int) $v > 0),
        )));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function normalizeUpperStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => is_string($v) ? strtoupper(trim($v)) : '', $raw),
            static fn (string $v): bool => $v !== '',
        )));
    }

    /**
     * @return list<string>
     */
    private function normalizeLowerStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => is_string($v) ? strtolower(trim($v)) : '', $raw),
            static fn (string $v): bool => $v !== '',
        )));
    }
}
