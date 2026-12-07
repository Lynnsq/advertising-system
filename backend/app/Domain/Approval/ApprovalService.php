<?php

declare(strict_types=1);

namespace App\Domain\Approval;

use App\Domain\Ads\AdEntityMutationService;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Ads\BulkAdMutationService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Automation\RuleEngineService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdCampaign;
use App\Models\ApprovalRequest;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\DssLineItem;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\MetricsCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ApprovalService
{
    public function __construct(
        private readonly ApprovalPolicyService $policyService,
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     */
    public function evaluateCampaignMutation(
        User $user,
        AdCampaign $campaign,
        array $attributes,
        string $actionType,
        string $idempotencyKey,
        array $options = [],
    ): ?ApprovalRequest {
        $tenantId = (int) $campaign->tenant_id;
        $tenant = $this->resolveTenant($tenantId);

        if (! $this->policyService->userSubjectToApproval($user, $tenant)) {
            return null;
        }

        if (! array_key_exists('daily_budget', $attributes) || $attributes['daily_budget'] === null || $attributes['daily_budget'] === '') {
            return null;
        }

        $rawNewBudget = $attributes['daily_budget'];
        if (! is_int($rawNewBudget) && ! is_float($rawNewBudget) && ! is_string($rawNewBudget)) {
            return null;
        }

        try {
            $newBudget = $this->metricsCalculator->normalizeDecimal($rawNewBudget, 2);
        } catch (InvalidArgumentException) {
            return null;
        }

        $oldBudget = $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2);
        $policy = $this->policyService->resolvePolicy($tenant);
        $riskReason = $this->policyService->checkBudgetIncrease($oldBudget, $newBudget, $policy);

        if ($riskReason === null) {
            return null;
        }

        $changes = $attributes;
        $changes['daily_budget'] = $newBudget;
        if (array_key_exists('total_budget', $changes)) {
            $changes['total_budget'] = ($changes['total_budget'] === null || $changes['total_budget'] === '')
                ? null
                : $this->metricsCalculator->normalizeDecimal(
                    is_numeric($changes['total_budget']) ? $changes['total_budget'] : (string) $changes['total_budget'],
                    2,
                );
        }

        $beforeSnapshot = [
            'id' => (int) $campaign->id,
            'name' => $campaign->name,
            'status' => $campaign->status,
            'daily_budget' => $oldBudget,
            'total_budget' => $campaign->total_budget !== null ? (string) $campaign->total_budget : null,
        ];

        $afterPreview = [
            'id' => (int) $campaign->id,
            'name' => $changes['name'] ?? $campaign->name,
            'status' => $changes['status'] ?? $campaign->status,
            'daily_budget' => $newBudget,
            'total_budget' => array_key_exists('total_budget', $changes)
                ? $changes['total_budget']
                : ($campaign->total_budget !== null ? (string) $campaign->total_budget : null),
        ];

        $targetSummary = Str::limit(
            sprintf('Campaign "%s" (#%d): daily_budget $%s -> $%s', $campaign->name, (int) $campaign->id, $oldBudget, $newBudget),
            255,
            '',
        );

        /** @var ApprovalRequest $approval */
        $approval = ApprovalRequest::query()->create([
            'tenant_id' => $tenantId,
            'requester_id' => (int) $user->id,
            'approver_id' => null,
            'trigger_type' => 'sensitive_op',
            'action_type' => $actionType,
            'target_summary' => $targetSummary,
            'payload' => [
                'entity_type' => 'campaign',
                'entity_id' => (int) $campaign->id,
                'entity_name' => $campaign->name,
                'external_id' => $campaign->external_id,
                'ad_account_id' => (int) $campaign->ad_account_id,
                'changes' => $changes,
                'before_snapshot' => $beforeSnapshot,
                'after_preview' => $afterPreview,
                'idempotency_key' => $idempotencyKey,
                'options' => $options,
            ],
            'risk_reason' => $riskReason,
            'status' => 'pending',
        ]);

        $this->auditLogger->log(
            module: 'approvals',
            action: $actionType,
            auditableType: AdCampaign::class,
            auditableId: (int) $campaign->id,
            before: $campaign->toArray(),
            after: [
                'approval_request_id' => (int) $approval->id,
                'changes' => $changes,
                'risk_reason' => $riskReason,
            ],
            actorType: 'human',
            executionStatus: 'pending_approval',
            tenantId: $tenantId,
            actor: $user,
        );

        return $this->loadApprovalRelations($approval);
    }

    /**
     * @param  list<AdCampaign>  $campaigns
     * @param  array<string, mixed>  $options
     */
    public function evaluateCampaignBatchMutation(
        User $user,
        array $campaigns,
        string $action,
        ?string $valueType,
        mixed $value,
        string $idempotencyKey,
        array $options = [],
    ): ?ApprovalRequest {
        if ($campaigns === []) {
            return null;
        }

        $tenantId = (int) $campaigns[0]->tenant_id;
        $tenant = $this->resolveTenant($tenantId);

        if (! $this->policyService->userSubjectToApproval($user, $tenant)) {
            return null;
        }

        $policy = $this->policyService->resolvePolicy($tenant);
        $normalizedAction = strtolower(trim($action));
        $normalizedValueType = $valueType !== null ? strtolower(trim($valueType)) : null;

        $ids = array_values(array_map(static fn (AdCampaign $c): int => (int) $c->id, $campaigns));
        $accountIds = array_values(array_unique(array_map(static fn (AdCampaign $c): int => (int) $c->ad_account_id, $campaigns)));

        $beforeSnapshots = [];
        $afterPreviews = [];
        $riskReason = null;

        if ($normalizedAction === 'pause') {
            $threshold = (int) $policy['approval_batch_pause_threshold'];
            if (count($campaigns) < $threshold) {
                return null;
            }

            foreach ($campaigns as $campaign) {
                $beforeSnapshots[] = [
                    'id' => (int) $campaign->id,
                    'name' => $campaign->name,
                    'status' => $campaign->status,
                    'daily_budget' => $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2),
                ];
                $afterPreviews[] = [
                    'id' => (int) $campaign->id,
                    'name' => $campaign->name,
                    'status' => 'paused',
                    'daily_budget' => $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2),
                ];
            }

            $riskReason = Str::limit(
                sprintf('Batch pause targets %d campaigns (threshold: %d)', count($campaigns), $threshold),
                500,
                '',
            );
            $targetSummary = Str::limit(
                sprintf(
                    'Batch pause %d campaigns (%s)',
                    count($campaigns),
                    implode(', ', array_slice(array_map(static fn (AdCampaign $c): string => $c->name, $campaigns), 0, 3)),
                ),
                255,
                '',
            );
        } elseif (in_array($normalizedAction, ['set_daily_budget', 'adjust_daily_budget_pct', 'adjust_daily_budget_fixed'], true)) {
            if ($value === null || $value === '' || (! is_int($value) && ! is_float($value) && ! is_string($value))) {
                return null;
            }

            $breaches = [];
            foreach ($campaigns as $campaign) {
                $oldDaily = $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2);

                try {
                    $newDaily = $this->computeBatchCampaignDailyBudget($oldDaily, $normalizedAction, $normalizedValueType, $value);
                } catch (InvalidArgumentException) {
                    return null;
                }

                $campaignBreach = $this->policyService->checkBudgetIncrease($oldDaily, $newDaily, $policy);
                if ($campaignBreach !== null) {
                    $breaches[] = "{$campaign->name}: {$campaignBreach}";
                }

                $beforeSnapshots[] = [
                    'id' => (int) $campaign->id,
                    'name' => $campaign->name,
                    'status' => $campaign->status,
                    'daily_budget' => $oldDaily,
                ];
                $afterPreviews[] = [
                    'id' => (int) $campaign->id,
                    'name' => $campaign->name,
                    'status' => $campaign->status,
                    'daily_budget' => $newDaily,
                    'breached' => $campaignBreach !== null,
                ];
            }

            if ($breaches === []) {
                return null;
            }

            $riskReason = Str::limit(implode(' | ', $breaches), 500, '');
            $targetSummary = Str::limit(
                sprintf('Batch %s on %d campaigns', $normalizedAction, count($campaigns)),
                255,
                '',
            );
        } else {
            return null;
        }

        $actionType = "batch_{$normalizedAction}_campaigns";

        /** @var ApprovalRequest $approval */
        $approval = ApprovalRequest::query()->create([
            'tenant_id' => $tenantId,
            'requester_id' => (int) $user->id,
            'approver_id' => null,
            'trigger_type' => 'sensitive_op',
            'action_type' => $actionType,
            'target_summary' => $targetSummary,
            'payload' => [
                'entity_type' => 'campaigns',
                'ids' => $ids,
                'ad_account_id' => count($accountIds) === 1 ? $accountIds[0] : null,
                'ad_account_ids' => $accountIds,
                'action' => $normalizedAction,
                'value_type' => $normalizedValueType,
                'value' => $value,
                'before_snapshot' => $beforeSnapshots,
                'after_preview' => $afterPreviews,
                'idempotency_key' => $idempotencyKey,
                'options' => $options,
            ],
            'risk_reason' => $riskReason,
            'status' => 'pending',
        ]);

        $this->auditLogger->log(
            module: 'approvals',
            action: $actionType,
            auditableType: AdCampaign::class,
            auditableId: count($ids) === 1 ? $ids[0] : null,
            before: [
                'ids' => $ids,
                'snapshots' => $beforeSnapshots,
            ],
            after: [
                'approval_request_id' => (int) $approval->id,
                'action' => $normalizedAction,
                'value_type' => $normalizedValueType,
                'value' => $value,
                'after_preview' => $afterPreviews,
                'risk_reason' => $riskReason,
            ],
            actorType: 'human',
            executionStatus: 'pending_approval',
            tenantId: $tenantId,
            actor: $user,
        );

        return $this->loadApprovalRelations($approval);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     */
    public function evaluateDssLineItemMutation(
        User $user,
        DssLineItem $lineItem,
        array $attributes,
        string $actionType,
        string $idempotencyKey,
        array $options = [],
    ): ?ApprovalRequest {
        $tenantId = (int) $lineItem->tenant_id;
        $tenant = $this->resolveTenant($tenantId);

        if (! $this->policyService->userSubjectToApproval($user, $tenant)) {
            return null;
        }

        if (! array_key_exists('budget', $attributes) || $attributes['budget'] === null || $attributes['budget'] === '') {
            return null;
        }

        $rawNewBudget = $attributes['budget'];
        if (! is_int($rawNewBudget) && ! is_float($rawNewBudget) && ! is_string($rawNewBudget)) {
            return null;
        }

        try {
            $newBudget = $this->metricsCalculator->normalizeDecimal($rawNewBudget, 2);
        } catch (InvalidArgumentException) {
            return null;
        }

        $oldBudget = $this->metricsCalculator->normalizeDecimal((string) $lineItem->budget, 2);
        $policy = $this->policyService->resolvePolicy($tenant);
        $riskReason = $this->policyService->checkBudgetIncrease($oldBudget, $newBudget, $policy);

        if ($riskReason === null) {
            return null;
        }

        $changes = $attributes;
        $changes['budget'] = $newBudget;
        if (array_key_exists('cpm_bid', $changes) && is_numeric($changes['cpm_bid'])) {
            $changes['cpm_bid'] = $this->metricsCalculator->normalizeDecimal($changes['cpm_bid'], 4);
        }

        $beforeSnapshot = [
            'id' => (int) $lineItem->id,
            'name' => $lineItem->name,
            'status' => $lineItem->status,
            'cpm_bid' => $this->metricsCalculator->normalizeDecimal((string) $lineItem->cpm_bid, 4),
            'budget' => $oldBudget,
        ];

        $afterPreview = [
            'id' => (int) $lineItem->id,
            'name' => $changes['name'] ?? $lineItem->name,
            'status' => $changes['status'] ?? $lineItem->status,
            'cpm_bid' => $changes['cpm_bid'] ?? $this->metricsCalculator->normalizeDecimal((string) $lineItem->cpm_bid, 4),
            'budget' => $newBudget,
        ];

        $targetSummary = Str::limit(
            sprintf('DSS Line Item "%s" (#%d): budget $%s -> $%s', $lineItem->name, (int) $lineItem->id, $oldBudget, $newBudget),
            255,
            '',
        );

        /** @var ApprovalRequest $approval */
        $approval = ApprovalRequest::query()->create([
            'tenant_id' => $tenantId,
            'requester_id' => (int) $user->id,
            'approver_id' => null,
            'trigger_type' => 'sensitive_op',
            'action_type' => $actionType,
            'target_summary' => $targetSummary,
            'payload' => [
                'entity_type' => 'dss_line_item',
                'entity_id' => (int) $lineItem->id,
                'entity_name' => $lineItem->name,
                'external_id' => $lineItem->external_id,
                'ad_account_id' => (int) $lineItem->ad_account_id,
                'campaign_id' => (int) $lineItem->campaign_id,
                'changes' => $changes,
                'before_snapshot' => $beforeSnapshot,
                'after_preview' => $afterPreview,
                'idempotency_key' => $idempotencyKey,
                'options' => $options,
            ],
            'risk_reason' => $riskReason,
            'status' => 'pending',
        ]);

        $this->auditLogger->log(
            module: 'approvals',
            action: $actionType,
            auditableType: DssLineItem::class,
            auditableId: (int) $lineItem->id,
            before: $lineItem->toArray(),
            after: [
                'approval_request_id' => (int) $approval->id,
                'changes' => $changes,
                'risk_reason' => $riskReason,
            ],
            actorType: 'human',
            executionStatus: 'pending_approval',
            tenantId: $tenantId,
            actor: $user,
        );

        return $this->loadApprovalRelations($approval);
    }

    public function createForAutomationRuleRun(
        AutomationRule $rule,
        AutomationRuleRun $run,
        ?User $requester = null,
    ): ApprovalRequest {
        $tenantId = (int) $run->tenant_id;
        $previewItems = is_array($run->preview_items)
            ? array_slice(array_values($run->preview_items), 0, 50)
            : [];

        $requesterId = $requester?->id ?? ($run->triggered_by_user_id !== null ? (int) $run->triggered_by_user_id : null);

        /** @var ApprovalRequest $approval */
        $approval = ApprovalRequest::query()->create([
            'tenant_id' => $tenantId,
            'requester_id' => $requesterId,
            'approver_id' => null,
            'trigger_type' => 'rule_action',
            'action_type' => 'automation_rule_run',
            'target_summary' => Str::limit(
                sprintf('Rule "%s" (%s): %d matched', $rule->name, $rule->entity_type, (int) $run->matched_count),
                255,
                '',
            ),
            'payload' => [
                'rule_id' => (int) $rule->id,
                'rule_name' => $rule->name,
                'rule_run_id' => (int) $run->id,
                'entity_type' => $rule->entity_type,
                'matched_count' => (int) $run->matched_count,
                'preview_items' => $previewItems,
            ],
            'risk_reason' => Str::limit(
                sprintf(
                    'Automation rule "%s" requires approval before execution (%d matched, %d skipped).',
                    $rule->name,
                    (int) $run->matched_count,
                    (int) $run->skipped_count,
                ),
                500,
                '',
            ),
            'status' => 'pending',
        ]);

        return $this->loadApprovalRelations($approval);
    }

    public function syncRuleRunDecision(
        AutomationRuleRun $run,
        string $status,
        User $approver,
        ?string $note = null,
    ): void {
        $tenantId = (int) $run->tenant_id;
        $runId = (int) $run->id;
        $normalizedNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        $now = Carbon::now('UTC');

        $pendingApprovals = ApprovalRequest::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->where('trigger_type', 'rule_action')
            ->where('status', 'pending')
            ->where('payload->rule_run_id', $runId)
            ->get();

        foreach ($pendingApprovals as $approval) {
            $updates = [
                'status' => $status,
                'approver_id' => (int) $approver->id,
                'decision_note' => $normalizedNote,
                'decided_at' => $now,
            ];

            if ($status === 'executed') {
                $updates['executed_at'] = $now;
            }

            $approval->forceFill($updates)->save();
        }
    }

    public function approve(ApprovalRequest $approval, User $approver, ?string $decisionNote = null): ApprovalRequest
    {
        if ($approval->requester_id !== null && (int) $approval->requester_id === (int) $approver->id) {
            throw new AccessDeniedHttpException('Requester cannot approve their own request.');
        }

        if ($approval->status !== 'pending') {
            throw new ConflictHttpException('Only pending approval requests can be approved.');
        }

        $tenantId = (int) $approval->tenant_id;
        $normalizedNote = $decisionNote !== null && trim($decisionNote) !== '' ? trim($decisionNote) : null;

        return $this->tenantContext->runInTenant($tenantId, function () use ($approval, $approver, $normalizedNote, $tenantId): ApprovalRequest {
            $before = $approval->toArray();
            $payload = is_array($approval->payload) ? $approval->payload : [];
            $now = Carbon::now('UTC');
            $executionResult = [];

            if ($approval->trigger_type === 'rule_action') {
                $ruleRunId = (int) ($payload['rule_run_id'] ?? 0);
                /** @var AutomationRuleRun|null $run */
                $run = AutomationRuleRun::query()
                    ->with(['rule' => static fn ($q) => $q->withTrashed()])
                    ->find($ruleRunId);

                if (! $run instanceof AutomationRuleRun) {
                    throw new NotFoundHttpException('Target automation rule run not found.');
                }

                $scopeFilter = ($run->rule instanceof AutomationRule && is_array($run->rule->scope_filter))
                    ? $run->rule->scope_filter
                    : [];

                if (! $approver->is_platform_admin && ! $this->scopeGuard->allowsAutomationScopeFilter($approver, $scopeFilter)) {
                    throw new AccessDeniedHttpException('Insufficient data scope to approve this automation rule run.');
                }

                $executedRun = app(RuleEngineService::class)->approveRun($run, $approver, $normalizedNote);
                $executionResult = [
                    'rule_run_id' => (int) $executedRun->id,
                    'run_status' => $executedRun->status,
                    'matched_count' => (int) $executedRun->matched_count,
                    'executed_count' => (int) $executedRun->executed_count,
                    'skipped_count' => (int) $executedRun->skipped_count,
                    'failed_count' => (int) $executedRun->failed_count,
                ];
            } elseif ($approval->trigger_type === 'sensitive_op') {
                $entityType = (string) ($payload['entity_type'] ?? '');
                $freshIdempotencyKey = "approval:{$approval->id}:{$approver->id}";
                $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];

                if ($entityType === 'campaign') {
                    $entityId = (int) ($payload['entity_id'] ?? 0);
                    $campaign = $this->dataScopeResolver->withoutAdDataScope(
                        static fn (): ?AdCampaign => AdCampaign::query()->find($entityId),
                    );

                    if (! $campaign instanceof AdCampaign) {
                        throw new NotFoundHttpException('Target campaign not found.');
                    }

                    if (! $this->scopeGuard->allowsCampaign($approver, $campaign)) {
                        throw new AccessDeniedHttpException('Insufficient data scope to approve this campaign request.');
                    }

                    $changes = is_array($payload['changes'] ?? null) ? $payload['changes'] : [];
                    $result = app(AdEntityMutationService::class)->inlineUpdate(
                        entity: $campaign,
                        adAccountId: (int) $campaign->ad_account_id,
                        entityType: 'campaign',
                        attributesToSave: $changes,
                        idempotencyKey: $freshIdempotencyKey,
                        options: $options,
                    );

                    /** @var AdCampaign $updatedCampaign */
                    $updatedCampaign = $result['entity'];
                    $executionResult = [
                        'entity_type' => 'campaign',
                        'entity_id' => (int) $updatedCampaign->id,
                        'daily_budget' => (string) $updatedCampaign->daily_budget,
                        'sync_state' => $updatedCampaign->sync_state,
                        'rate_limited' => (bool) ($result['rate_limited'] ?? false),
                        'sync_failed' => (bool) ($result['sync_failed'] ?? false),
                        'error_message' => $result['error_message'] ?? null,
                    ];
                } elseif ($entityType === 'dss_line_item') {
                    $entityId = (int) ($payload['entity_id'] ?? 0);
                    $lineItem = $this->dataScopeResolver->withoutAdDataScope(
                        static fn (): ?DssLineItem => DssLineItem::query()->find($entityId),
                    );

                    if (! $lineItem instanceof DssLineItem) {
                        throw new NotFoundHttpException('Target DSS line item not found.');
                    }

                    if (! $this->scopeGuard->allowsDssLineItem($approver, $lineItem)) {
                        throw new AccessDeniedHttpException('Insufficient data scope to approve this DSS line item request.');
                    }

                    $changes = is_array($payload['changes'] ?? null) ? $payload['changes'] : [];
                    $result = app(AdEntityMutationService::class)->inlineUpdate(
                        entity: $lineItem,
                        adAccountId: (int) $lineItem->ad_account_id,
                        entityType: 'dss_line_item',
                        attributesToSave: $changes,
                        idempotencyKey: $freshIdempotencyKey,
                        options: $options,
                    );

                    /** @var DssLineItem $updatedLineItem */
                    $updatedLineItem = $result['entity'];
                    $executionResult = [
                        'entity_type' => 'dss_line_item',
                        'entity_id' => (int) $updatedLineItem->id,
                        'budget' => (string) $updatedLineItem->budget,
                        'sync_state' => $updatedLineItem->sync_state,
                        'rate_limited' => (bool) ($result['rate_limited'] ?? false),
                        'sync_failed' => (bool) ($result['sync_failed'] ?? false),
                        'error_message' => $result['error_message'] ?? null,
                    ];
                } elseif ($entityType === 'campaigns') {
                    $ids = array_values(array_map(static fn (mixed $v): int => (int) $v, (array) ($payload['ids'] ?? [])));
                    $action = (string) ($payload['action'] ?? '');
                    $valueType = isset($payload['value_type']) && is_string($payload['value_type']) ? $payload['value_type'] : null;
                    $value = $payload['value'] ?? null;

                    $bulkResult = app(BulkAdMutationService::class)->handle(
                        user: $approver,
                        entityType: 'campaigns',
                        payload: [
                            'ids' => $ids,
                            'action' => $action,
                            'value_type' => $valueType,
                            'value' => $value,
                        ],
                        idempotencyKey: $freshIdempotencyKey,
                        options: $options,
                    );

                    $executionResult = $bulkResult['data'];
                } else {
                    throw new ConflictHttpException("Unsupported approval entity type: {$entityType}");
                }
            } else {
                throw new ConflictHttpException("Unsupported approval trigger type: {$approval->trigger_type}");
            }

            $approval->refresh();
            $updatedPayload = is_array($approval->payload) ? $approval->payload : $payload;
            $updatedPayload['execution_result'] = $executionResult;

            $approval->forceFill([
                'status' => 'executed',
                'approver_id' => (int) $approver->id,
                'decision_note' => $normalizedNote,
                'decided_at' => $approval->decided_at ?? $now,
                'executed_at' => $approval->executed_at ?? $now,
                'payload' => $updatedPayload,
            ])->save();

            $fresh = $this->loadApprovalRelations($approval);

            $this->auditLogger->log(
                module: 'approvals',
                action: 'approve_request',
                auditableType: ApprovalRequest::class,
                auditableId: (int) $approval->id,
                before: $before,
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'success',
                tenantId: $tenantId,
                actor: $approver,
            );

            return $fresh;
        });
    }

    public function reject(ApprovalRequest $approval, User $approver, ?string $decisionNote = null): ApprovalRequest
    {
        if ($approval->requester_id !== null && (int) $approval->requester_id === (int) $approver->id) {
            throw new AccessDeniedHttpException('Requester cannot reject their own request.');
        }

        if ($approval->status !== 'pending') {
            throw new ConflictHttpException('Only pending approval requests can be rejected.');
        }

        $tenantId = (int) $approval->tenant_id;
        $normalizedNote = $decisionNote !== null && trim($decisionNote) !== '' ? trim($decisionNote) : null;

        return $this->tenantContext->runInTenant($tenantId, function () use ($approval, $approver, $normalizedNote, $tenantId): ApprovalRequest {
            $before = $approval->toArray();
            $payload = is_array($approval->payload) ? $approval->payload : [];
            $now = Carbon::now('UTC');

            if ($approval->trigger_type === 'rule_action') {
                $ruleRunId = (int) ($payload['rule_run_id'] ?? 0);
                /** @var AutomationRuleRun|null $run */
                $run = AutomationRuleRun::query()
                    ->with(['rule' => static fn ($q) => $q->withTrashed()])
                    ->find($ruleRunId);

                if ($run instanceof AutomationRuleRun) {
                    $scopeFilter = ($run->rule instanceof AutomationRule && is_array($run->rule->scope_filter))
                        ? $run->rule->scope_filter
                        : [];

                    if (! $approver->is_platform_admin && ! $this->scopeGuard->allowsAutomationScopeFilter($approver, $scopeFilter)) {
                        throw new AccessDeniedHttpException('Insufficient data scope to reject this automation rule run.');
                    }

                    if ($run->status === 'pending_approval') {
                        app(RuleEngineService::class)->rejectRun($run, $approver, $normalizedNote);
                    }
                }
            }

            $approval->refresh();
            $approval->forceFill([
                'status' => 'rejected',
                'approver_id' => (int) $approver->id,
                'decision_note' => $normalizedNote,
                'decided_at' => $approval->decided_at ?? $now,
            ])->save();

            $fresh = $this->loadApprovalRelations($approval);

            $this->auditLogger->log(
                module: 'approvals',
                action: 'reject_request',
                auditableType: ApprovalRequest::class,
                auditableId: (int) $approval->id,
                before: $before,
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'success',
                tenantId: $tenantId,
                actor: $approver,
            );

            return $fresh;
        });
    }

    private function loadApprovalRelations(ApprovalRequest $approval): ApprovalRequest
    {
        $approval->load([
            'requester' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class),
            'approver' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class),
        ]);

        return $approval;
    }

    private function resolveTenant(int $tenantId): ?Tenant
    {
        $contextTenant = $this->tenantContext->tenant();
        if ($contextTenant instanceof Tenant && (int) $contextTenant->id === $tenantId) {
            return $contextTenant;
        }

        return Tenant::query()->find($tenantId);
    }

    private function computeBatchCampaignDailyBudget(
        string $current,
        string $action,
        ?string $valueType,
        mixed $value,
    ): string {
        $rawValue = is_numeric($value) ? $value : (string) $value;
        $normalizedInput = $this->metricsCalculator->normalizeDecimal($rawValue, 4);

        $mode = match (true) {
            str_ends_with($action, '_pct'), $valueType === 'percent', $valueType === 'delta_percent' => 'percent',
            str_ends_with($action, '_fixed'), $valueType === 'delta_fixed' => 'delta_fixed',
            default => 'fixed',
        };

        return match ($mode) {
            'percent' => $this->metricsCalculator->roundHalfUp(
                bcmul(
                    $current,
                    bcadd('1', bcdiv($normalizedInput, '100', 8), 8),
                    8,
                ),
                2,
            ),
            'delta_fixed' => $this->metricsCalculator->roundHalfUp(
                bcadd($current, $normalizedInput, 4),
                2,
            ),
            default => $this->metricsCalculator->roundHalfUp($normalizedInput, 2),
        };
    }
}
