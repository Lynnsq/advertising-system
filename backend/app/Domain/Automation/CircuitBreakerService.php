<?php

declare(strict_types=1);

namespace App\Domain\Automation;

use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\EventAnnotationRecorder;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\SendAlertNotificationJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdDailyMetric;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class CircuitBreakerService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly CurrencyConverter $currencyConverter,
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
        private readonly DingTalkNotifier $dingTalkNotifier,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>|null  $simulatedMetrics
     * @return array{
     *     evaluated_rules: int,
     *     triggered_count: int,
     *     circuit_breaker_count: int,
     *     skipped_cooldown_count: int,
     *     logs: list<AlertLog>,
     * }
     */
    public function evaluateForTenant(
        int $tenantId,
        array $filters = [],
        bool $dryRun = false,
        bool $force = false,
        ?array $simulatedMetrics = null,
        ?User $actor = null,
    ): array {
        return $this->tenantContext->runInTenant($tenantId, function () use (
            $tenantId,
            $filters,
            $dryRun,
            $force,
            $simulatedMetrics,
            $actor,
        ): array {
            $tenant = Tenant::query()->find($tenantId);
            $tenantCurrency = strtoupper(trim((string) ($tenant?->default_currency ?? 'USD')));

            $rules = $this->dataScopeResolver->withoutAdDataScope(function () use ($tenantId, $filters): array {
                $query = AlertRule::query()
                    ->where('tenant_id', $tenantId)
                    ->where('is_enabled', true)
                    ->orderBy('id');

                if (isset($filters['alert_rule_id']) && is_numeric($filters['alert_rule_id']) && (int) $filters['alert_rule_id'] > 0) {
                    $query->where('id', (int) $filters['alert_rule_id']);
                }

                if (isset($filters['metric_type']) && is_string($filters['metric_type']) && trim($filters['metric_type']) !== '') {
                    $query->where('metric_type', trim($filters['metric_type']));
                }

                if (isset($filters['ad_account_id']) && is_numeric($filters['ad_account_id']) && (int) $filters['ad_account_id'] > 0) {
                    $filterAccountId = (int) $filters['ad_account_id'];
                    $query->where(static function ($sub) use ($filterAccountId): void {
                        $sub->whereNull('ad_account_id')
                            ->orWhere('ad_account_id', $filterAccountId);
                    });
                }

                return $query->get()->all();
            });

            if ($actor instanceof User) {
                $rules = array_values(array_filter(
                    $rules,
                    fn (AlertRule $rule): bool => $this->scopeGuard->allowsAlertRule($actor, $rule),
                ));
            }

            $evaluatedRules = 0;
            $triggeredCount = 0;
            $circuitBreakerCount = 0;
            $skippedCooldownCount = 0;
            $logs = [];

            $filterAccountId = isset($filters['ad_account_id']) && is_numeric($filters['ad_account_id']) && (int) $filters['ad_account_id'] > 0
                ? (int) $filters['ad_account_id']
                : null;

            foreach ($rules as $rule) {
                $evaluatedRules++;
                $now = Carbon::now('UTC');
                $cooldownMinutes = max(0, (int) $rule->cooldown_minutes);

                if (
                    ! $force
                    && $cooldownMinutes > 0
                    && $rule->last_triggered_at !== null
                    && $rule->last_triggered_at->greaterThanOrEqualTo($now->copy()->subMinutes($cooldownMinutes))
                ) {
                    $skippedCooldownCount++;

                    continue;
                }

                $targetAccountIds = $this->resolveTargetAccountIds($tenantId, $rule, $filterAccountId);
                if ($targetAccountIds === []) {
                    continue;
                }

                $targetCampaigns = $this->resolveTargetEnabledCampaigns($tenantId, $targetAccountIds, $rule, $simulatedMetrics);

                $evaluation = $this->evaluateRuleMetric(
                    tenantId: $tenantId,
                    tenantCurrency: $tenantCurrency,
                    rule: $rule,
                    targetAccountIds: $targetAccountIds,
                    targetCampaigns: $targetCampaigns,
                    simulatedMetrics: $simulatedMetrics,
                );

                if (! $evaluation['triggered']) {
                    continue;
                }

                $triggeredCount++;

                /** @var list<AdCampaign> $campaignsToPause */
                $campaignsToPause = $evaluation['campaigns_to_pause'];
                $pausedCampaignIds = [];
                $circuitBreakerApplied = false;

                if ($rule->auto_circuit_break && $campaignsToPause !== []) {
                    if ($dryRun) {
                        $circuitBreakerApplied = true;
                        $circuitBreakerCount++;
                    } else {
                        foreach ($campaignsToPause as $campaign) {
                            $paused = $this->pauseCampaignByCircuitBreaker(
                                campaign: $campaign,
                                rule: $rule,
                                observedValue: (string) $evaluation['observed_value'],
                                thresholdValue: (string) $evaluation['threshold_value'],
                                tenantId: $tenantId,
                                now: $now,
                                actor: $actor,
                            );

                            if ($paused) {
                                $pausedCampaignIds[] = (int) $campaign->id;
                            }
                        }

                        if ($pausedCampaignIds !== []) {
                            $circuitBreakerApplied = true;
                            $circuitBreakerCount++;
                        }
                    }
                }

                $primaryAccountId = $this->resolvePrimaryAccountId($rule, $filterAccountId, $campaignsToPause);
                $primaryCampaignId = $campaignsToPause !== [] ? (int) $campaignsToPause[0]->id : null;

                $snapshot = [
                    ...$evaluation['snapshot'],
                    'threshold_value' => (string) $evaluation['threshold_value'],
                    'observed_value' => (string) $evaluation['observed_value'],
                    'dry_run' => $dryRun,
                    'auto_circuit_break' => (bool) $rule->auto_circuit_break,
                    'paused_campaign_ids' => $dryRun
                        ? array_map(static fn (AdCampaign $c): int => (int) $c->id, $campaignsToPause)
                        : $pausedCampaignIds,
                ];

                $targetInfo = $this->dingTalkNotifier->resolveTarget($rule, $tenant);
                $deliveryMode = in_array($rule->delivery_mode, ['mock', 'real'], true)
                    ? $rule->delivery_mode
                    : 'mock';
                $maskedTarget = $targetInfo['masked_url']
                    ?? ($deliveryMode === 'mock' ? 'mock://dingtalk-local-sink' : null);

                $title = $this->buildAlertTitle($rule, (string) $evaluation['observed_value'], (string) $evaluation['threshold_value']);
                $message = $this->buildAlertMessage(
                    rule: $rule,
                    observedValue: (string) $evaluation['observed_value'],
                    thresholdValue: (string) $evaluation['threshold_value'],
                    circuitBreakerApplied: $circuitBreakerApplied,
                    pausedCampaignIds: $snapshot['paused_campaign_ids'],
                    dryRun: $dryRun,
                );

                if ($dryRun) {
                    $previewLog = new AlertLog([
                        'tenant_id' => $tenantId,
                        'alert_rule_id' => (int) $rule->id,
                        'ad_account_id' => $primaryAccountId,
                        'campaign_id' => $primaryCampaignId,
                        'metric_type' => $rule->metric_type,
                        'severity' => $rule->severity,
                        'title' => $title,
                        'message' => $message,
                        'metric_snapshot' => $snapshot,
                        'circuit_breaker_applied' => $circuitBreakerApplied,
                        'delivery_channel' => $rule->channel ?: 'dingtalk',
                        'delivery_mode' => $deliveryMode,
                        'webhook_target_masked' => $maskedTarget,
                        'delivery_status' => 'pending',
                        'triggered_at' => $now,
                    ]);
                    $previewLog->setAttribute('id', 0);
                    $previewLog->setRelation('rule', $rule);
                    $logs[] = $previewLog;

                    continue;
                }

                /** @var AlertLog $alertLog */
                $alertLog = AlertLog::query()->create([
                    'tenant_id' => $tenantId,
                    'alert_rule_id' => (int) $rule->id,
                    'ad_account_id' => $primaryAccountId,
                    'campaign_id' => $primaryCampaignId,
                    'metric_type' => $rule->metric_type,
                    'severity' => $rule->severity,
                    'title' => $title,
                    'message' => $message,
                    'metric_snapshot' => $snapshot,
                    'circuit_breaker_applied' => $circuitBreakerApplied,
                    'delivery_channel' => $rule->channel ?: 'dingtalk',
                    'delivery_mode' => $deliveryMode,
                    'webhook_target_masked' => $maskedTarget,
                    'delivery_status' => 'pending',
                    'triggered_at' => $now,
                ]);

                $rule->forceFill(['last_triggered_at' => $now])->save();

                SendAlertNotificationJob::dispatch((int) $alertLog->id)->onQueue('alerts');

                $freshLog = $this->dataScopeResolver->withoutAdDataScope(
                    static fn (): ?AlertLog => AlertLog::query()
                        ->with(['rule', 'adAccount', 'campaign'])
                        ->find((int) $alertLog->id),
                );

                $logs[] = $freshLog ?? $alertLog;
            }

            return [
                'evaluated_rules' => $evaluatedRules,
                'triggered_count' => $triggeredCount,
                'circuit_breaker_count' => $circuitBreakerCount,
                'skipped_cooldown_count' => $skippedCooldownCount,
                'logs' => $logs,
            ];
        });
    }

    /**
     * @return list<int>
     */
    private function resolveTargetAccountIds(int $tenantId, AlertRule $rule, ?int $filterAccountId): array
    {
        if ($filterAccountId !== null) {
            if ($rule->ad_account_id !== null && (int) $rule->ad_account_id !== $filterAccountId) {
                return [];
            }

            return [$filterAccountId];
        }

        if ($rule->ad_account_id !== null) {
            return [(int) $rule->ad_account_id];
        }

        return $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->values()
                ->all(),
        );
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  array<string, mixed>|null  $simulatedMetrics
     * @return list<AdCampaign>
     */
    private function resolveTargetEnabledCampaigns(
        int $tenantId,
        array $targetAccountIds,
        AlertRule $rule,
        ?array $simulatedMetrics,
    ): array {
        if ($targetAccountIds === []) {
            return [];
        }

        $extraConfig = is_array($rule->extra_config) ? $rule->extra_config : [];
        $configuredCampaignIds = [];

        if (isset($simulatedMetrics['campaign_id']) && is_numeric($simulatedMetrics['campaign_id']) && (int) $simulatedMetrics['campaign_id'] > 0) {
            $configuredCampaignIds = [(int) $simulatedMetrics['campaign_id']];
        } elseif (isset($extraConfig['campaign_ids']) && is_array($extraConfig['campaign_ids'])) {
            $configuredCampaignIds = array_values(array_filter(
                array_map(static fn (mixed $id): int => (int) $id, $extraConfig['campaign_ids']),
                static fn (int $id): bool => $id > 0,
            ));
        }

        return $this->dataScopeResolver->withoutAdDataScope(static function () use ($tenantId, $targetAccountIds, $configuredCampaignIds): array {
            $query = AdCampaign::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->whereIn('ad_account_id', $targetAccountIds)
                ->where('status', 'enabled')
                ->orderBy('id');

            if ($configuredCampaignIds !== []) {
                $query->whereIn('id', $configuredCampaignIds);
            }

            return $query->get()->all();
        });
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<AdCampaign>  $targetCampaigns
     * @param  array<string, mixed>|null  $simulatedMetrics
     * @return array{
     *     triggered: bool,
     *     observed_value: string,
     *     threshold_value: string,
     *     campaigns_to_pause: list<AdCampaign>,
     *     snapshot: array<string, mixed>,
     * }
     */
    private function evaluateRuleMetric(
        int $tenantId,
        string $tenantCurrency,
        AlertRule $rule,
        array $targetAccountIds,
        array $targetCampaigns,
        ?array $simulatedMetrics,
    ): array {
        $metricType = (string) $rule->metric_type;
        $threshold = $this->metricsCalculator->normalizeDecimal((string) $rule->threshold_value, 4);

        if ($simulatedMetrics !== null && array_key_exists($metricType, $simulatedMetrics)) {
            $simRaw = $simulatedMetrics[$metricType];
            if (is_int($simRaw) || is_float($simRaw) || is_string($simRaw)) {
                try {
                    $observed = $this->metricsCalculator->normalizeDecimal($simRaw, 4);
                    $triggered = bccomp($observed, $threshold, 4) >= 0;

                    return [
                        'triggered' => $triggered,
                        'observed_value' => $observed,
                        'threshold_value' => $threshold,
                        'campaigns_to_pause' => $triggered ? $targetCampaigns : [],
                        'snapshot' => [
                            'metric_type' => $metricType,
                            'simulated' => true,
                            'target_account_ids' => $targetAccountIds,
                        ],
                    ];
                } catch (InvalidArgumentException) {
                    // Fall back to database evaluation if simulated value is non-numeric
                }
            }
        }

        return match ($metricType) {
            'burn_rate' => $this->evaluateBurnRate($tenantId, $rule, $targetAccountIds, $targetCampaigns, $threshold),
            'cpc_spike' => $this->evaluateCpcSpike($tenantId, $tenantCurrency, $rule, $targetAccountIds, $targetCampaigns, $threshold),
            'cvr_drop' => $this->evaluateCvrDrop($tenantId, $rule, $targetAccountIds, $targetCampaigns, $threshold),
            'api_failure' => $this->evaluateApiFailure($tenantId, $rule, $targetAccountIds, $targetCampaigns, $threshold),
            default => [
                'triggered' => false,
                'observed_value' => '0.0000',
                'threshold_value' => $threshold,
                'campaigns_to_pause' => [],
                'snapshot' => ['metric_type' => $metricType],
            ],
        };
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<AdCampaign>  $targetCampaigns
     * @return array{
     *     triggered: bool,
     *     observed_value: string,
     *     threshold_value: string,
     *     campaigns_to_pause: list<AdCampaign>,
     *     snapshot: array<string, mixed>,
     * }
     */
    private function evaluateBurnRate(
        int $tenantId,
        AlertRule $rule,
        array $targetAccountIds,
        array $targetCampaigns,
        string $threshold,
    ): array {
        if ($targetCampaigns === []) {
            return [
                'triggered' => false,
                'observed_value' => '0.0000',
                'threshold_value' => $threshold,
                'campaigns_to_pause' => [],
                'snapshot' => [
                    'metric_type' => 'burn_rate',
                    'simulated' => false,
                    'evaluated_campaigns' => 0,
                ],
            ];
        }

        $campaignIds = array_map(static fn (AdCampaign $c): int => (int) $c->id, $targetCampaigns);
        $latestDate = $this->resolveLatestMetricDate($tenantId, $targetAccountIds, 'campaign', $campaignIds);
        $windowDays = max(1, (int) ceil(max(1, (int) $rule->comparison_window_hours) / 24));
        $fromDate = $latestDate->subDays($windowDays - 1)->format('Y-m-d');
        $toDate = $latestDate->format('Y-m-d');

        $accountCurrencies = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdAccount::withoutGlobalScopes()
                ->whereIn('id', $targetAccountIds)
                ->pluck('currency', 'id')
                ->all(),
        );

        $rows = $this->dataScopeResolver->withoutAdDataScope(
            static fn () => AdDailyMetric::query()
                ->select(['entity_id', 'currency'])
                ->selectRaw('SUM(spend) AS spend_sum')
                ->selectRaw('COUNT(DISTINCT metric_date) AS active_days')
                ->where('tenant_id', $tenantId)
                ->where('entity_type', 'campaign')
                ->whereIn('entity_id', $campaignIds)
                ->whereBetween('metric_date', [$fromDate, $toDate])
                ->groupBy(['entity_id', 'currency'])
                ->get(),
        );

        /** @var array<int, array{spend: string, days: int}> $spendByCampaign */
        $spendByCampaign = [];
        foreach ($rows as $row) {
            $cid = (int) $row->entity_id;
            $accountCurrency = 'USD';
            foreach ($targetCampaigns as $campaign) {
                if ((int) $campaign->id === $cid) {
                    $accountCurrency = strtoupper(trim((string) ($accountCurrencies[$campaign->ad_account_id] ?? 'USD')));

                    break;
                }
            }

            $convertedSpend = $this->safeConvert(
                (string) $row->spend_sum,
                strtoupper(trim((string) $row->currency)),
                $accountCurrency,
                $tenantId,
                $toDate,
                4,
            );

            $prevSpend = $spendByCampaign[$cid]['spend'] ?? '0.0000';
            $prevDays = $spendByCampaign[$cid]['days'] ?? 0;

            $spendByCampaign[$cid] = [
                'spend' => bcadd($prevSpend, $convertedSpend, 4),
                'days' => max($prevDays, (int) $row->active_days),
            ];
        }

        $maxObserved = '0.0000';
        $overBurning = [];
        $campaignBreakdown = [];

        foreach ($targetCampaigns as $campaign) {
            $cid = (int) $campaign->id;
            $budget = $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2);

            if (bccomp($budget, '0.00', 2) <= 0) {
                continue;
            }

            $totalSpend = $spendByCampaign[$cid]['spend'] ?? '0.0000';
            $daysCount = max(1, $spendByCampaign[$cid]['days'] ?? 1);
            $avgDailySpend = $windowDays === 1
                ? $totalSpend
                : $this->metricsCalculator->divide($totalSpend, (string) $daysCount, 4);

            $burnRatePct = $this->metricsCalculator->divide(bcmul($avgDailySpend, '100', 4), $budget, 4);

            if (bccomp($burnRatePct, $maxObserved, 4) > 0) {
                $maxObserved = $burnRatePct;
            }

            if (bccomp($burnRatePct, $threshold, 4) >= 0) {
                $overBurning[] = $campaign;
                $campaignBreakdown[] = [
                    'campaign_id' => $cid,
                    'campaign_name' => $campaign->name,
                    'daily_budget' => $budget,
                    'daily_spend' => $avgDailySpend,
                    'burn_rate_pct' => $burnRatePct,
                ];
            }
        }

        return [
            'triggered' => $overBurning !== [],
            'observed_value' => $maxObserved,
            'threshold_value' => $threshold,
            'campaigns_to_pause' => $overBurning,
            'snapshot' => [
                'metric_type' => 'burn_rate',
                'simulated' => false,
                'date_from' => $fromDate,
                'date_to' => $toDate,
                'evaluated_campaigns' => count($targetCampaigns),
                'offending_campaigns' => $campaignBreakdown,
            ],
        ];
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<AdCampaign>  $targetCampaigns
     * @return array{
     *     triggered: bool,
     *     observed_value: string,
     *     threshold_value: string,
     *     campaigns_to_pause: list<AdCampaign>,
     *     snapshot: array<string, mixed>,
     * }
     */
    private function evaluateCpcSpike(
        int $tenantId,
        string $tenantCurrency,
        AlertRule $rule,
        array $targetAccountIds,
        array $targetCampaigns,
        string $threshold,
    ): array {
        $entityType = 'account';
        $entityIds = $targetAccountIds;

        $latestDate = $this->resolveLatestMetricDate($tenantId, $targetAccountIds, $entityType, $entityIds);
        $recentDays = max(1, (int) ceil(max(1, (int) $rule->comparison_window_hours) / 24));
        $recentFrom = $latestDate->subDays($recentDays - 1);
        $baselineDays = max(7, $recentDays);
        $baselineTo = $recentFrom->subDay();
        $baselineFrom = $baselineTo->subDays($baselineDays - 1);

        $recent = $this->aggregateCpcStats($tenantId, $targetAccountIds, $entityType, $entityIds, $recentFrom->format('Y-m-d'), $latestDate->format('Y-m-d'), $tenantCurrency);
        $baseline = $this->aggregateCpcStats($tenantId, $targetAccountIds, $entityType, $entityIds, $baselineFrom->format('Y-m-d'), $baselineTo->format('Y-m-d'), $tenantCurrency);

        $increasePct = '0.0000';
        $triggered = false;

        if (bccomp($baseline['cpc'], '0.0000', 4) > 0 && $recent['clicks'] > 0) {
            $delta = bcsub($recent['cpc'], $baseline['cpc'], 4);
            $increasePct = $this->metricsCalculator->divide(bcmul($delta, '100', 4), $baseline['cpc'], 4);
            $triggered = bccomp($increasePct, $threshold, 4) >= 0;
        }

        return [
            'triggered' => $triggered,
            'observed_value' => $increasePct,
            'threshold_value' => $threshold,
            'campaigns_to_pause' => $triggered ? $targetCampaigns : [],
            'snapshot' => [
                'metric_type' => 'cpc_spike',
                'simulated' => false,
                'recent_cpc' => $recent['cpc'],
                'baseline_cpc' => $baseline['cpc'],
                'recent_clicks' => $recent['clicks'],
                'baseline_clicks' => $baseline['clicks'],
                'recent_period' => [$recentFrom->format('Y-m-d'), $latestDate->format('Y-m-d')],
                'baseline_period' => [$baselineFrom->format('Y-m-d'), $baselineTo->format('Y-m-d')],
            ],
        ];
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<AdCampaign>  $targetCampaigns
     * @return array{
     *     triggered: bool,
     *     observed_value: string,
     *     threshold_value: string,
     *     campaigns_to_pause: list<AdCampaign>,
     *     snapshot: array<string, mixed>,
     * }
     */
    private function evaluateCvrDrop(
        int $tenantId,
        AlertRule $rule,
        array $targetAccountIds,
        array $targetCampaigns,
        string $threshold,
    ): array {
        $entityType = 'account';
        $entityIds = $targetAccountIds;

        $latestDate = $this->resolveLatestMetricDate($tenantId, $targetAccountIds, $entityType, $entityIds);
        $recentDays = max(1, (int) ceil(max(1, (int) $rule->comparison_window_hours) / 24));
        $recentFrom = $latestDate->subDays($recentDays - 1);
        $baselineDays = max(7, $recentDays);
        $baselineTo = $recentFrom->subDay();
        $baselineFrom = $baselineTo->subDays($baselineDays - 1);

        $recent = $this->aggregateCvrStats($tenantId, $targetAccountIds, $entityType, $entityIds, $recentFrom->format('Y-m-d'), $latestDate->format('Y-m-d'));
        $baseline = $this->aggregateCvrStats($tenantId, $targetAccountIds, $entityType, $entityIds, $baselineFrom->format('Y-m-d'), $baselineTo->format('Y-m-d'));

        $dropPct = '0.0000';
        $triggered = false;

        if (bccomp($baseline['cvr'], '0.0000', 4) > 0 && $recent['clicks'] > 0) {
            $delta = bcsub($baseline['cvr'], $recent['cvr'], 4);
            $dropPct = $this->metricsCalculator->divide(bcmul($delta, '100', 4), $baseline['cvr'], 4);
            $triggered = bccomp($dropPct, $threshold, 4) >= 0;
        }

        return [
            'triggered' => $triggered,
            'observed_value' => $dropPct,
            'threshold_value' => $threshold,
            'campaigns_to_pause' => $triggered ? $targetCampaigns : [],
            'snapshot' => [
                'metric_type' => 'cvr_drop',
                'simulated' => false,
                'recent_cvr' => $recent['cvr'],
                'baseline_cvr' => $baseline['cvr'],
                'recent_orders' => $recent['orders'],
                'recent_clicks' => $recent['clicks'],
                'baseline_orders' => $baseline['orders'],
                'baseline_clicks' => $baseline['clicks'],
                'recent_period' => [$recentFrom->format('Y-m-d'), $latestDate->format('Y-m-d')],
                'baseline_period' => [$baselineFrom->format('Y-m-d'), $baselineTo->format('Y-m-d')],
            ],
        ];
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<AdCampaign>  $targetCampaigns
     * @return array{
     *     triggered: bool,
     *     observed_value: string,
     *     threshold_value: string,
     *     campaigns_to_pause: list<AdCampaign>,
     *     snapshot: array<string, mixed>,
     * }
     */
    private function evaluateApiFailure(
        int $tenantId,
        AlertRule $rule,
        array $targetAccountIds,
        array $targetCampaigns,
        string $threshold,
    ): array {
        $windowHours = max(1, (int) $rule->comparison_window_hours);
        $cutoff = Carbon::now('UTC')->subHours($windowHours);

        $failedAuditCount = AuditLog::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('execution_status', 'failed')
            ->where('created_at', '>=', $cutoff)
            ->count();

        $failedEntityCount = $this->dataScopeResolver->withoutAdDataScope(static function () use ($tenantId, $targetAccountIds, $cutoff): int {
            $count = 0;
            foreach ([AdCampaign::class, AdGroup::class, AdItem::class, AdKeyword::class, AdNegativeKeyword::class] as $modelClass) {
                $count += $modelClass::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('ad_account_id', $targetAccountIds)
                    ->where('sync_state', 'failed')
                    ->where('updated_at', '>=', $cutoff)
                    ->count();
            }

            return $count;
        });

        $effectiveFailureCount = max($failedAuditCount, $failedEntityCount);
        $observed = $this->metricsCalculator->normalizeDecimal((string) $effectiveFailureCount, 4);
        $triggered = bccomp($observed, $threshold, 4) >= 0;

        return [
            'triggered' => $triggered,
            'observed_value' => $observed,
            'threshold_value' => $threshold,
            'campaigns_to_pause' => $triggered ? $targetCampaigns : [],
            'snapshot' => [
                'metric_type' => 'api_failure',
                'simulated' => false,
                'window_hours' => $windowHours,
                'failed_audit_logs_count' => $failedAuditCount,
                'failed_sync_entities_count' => $failedEntityCount,
            ],
        ];
    }

    private function pauseCampaignByCircuitBreaker(
        AdCampaign $campaign,
        AlertRule $rule,
        string $observedValue,
        string $thresholdValue,
        int $tenantId,
        Carbon $now,
        ?User $actor,
    ): bool {
        $before = $campaign->toArray();
        $idempotencyKey = sprintf(
            'circuit-breaker:%d:%d:%s',
            (int) $rule->id,
            (int) $campaign->id,
            $now->format('YmdHis'),
        );

        try {
            $syncResult = $this->adapter->syncEntity(
                entityType: 'campaign',
                adAccountId: (int) $campaign->ad_account_id,
                payload: [
                    'id' => (int) $campaign->id,
                    'external_id' => $campaign->external_id,
                    'status' => 'paused',
                ],
                idempotencyKey: $idempotencyKey,
            );

            $campaign->forceFill([
                'status' => 'paused',
                'sync_state' => 'synced',
                'sync_error' => null,
                'last_synced_at' => $now,
                'external_updated_at' => $now,
            ])->save();

            $fresh = $campaign->fresh() ?? $campaign;

            $this->auditLogger->log(
                module: 'automation',
                action: 'circuit_breaker_pause',
                auditableType: AdCampaign::class,
                auditableId: $campaign->id,
                before: $before,
                after: $fresh->toArray(),
                actorType: 'system',
                executionStatus: 'success',
                apiLatencyMs: $syncResult->latencyMs,
                tenantId: $tenantId,
                actor: $actor,
            );

            $this->annotationRecorder->record(
                accountId: (int) $campaign->ad_account_id,
                entityType: 'campaign',
                entityId: $campaign->id,
                eventType: 'rule_executed',
                title: sprintf(
                    'Circuit breaker paused "%s" (%s=%s)',
                    Str::limit($campaign->name, 55),
                    $rule->metric_type,
                    $observedValue,
                ),
                detail: [
                    'alert_rule_id' => (int) $rule->id,
                    'metric_type' => $rule->metric_type,
                    'severity' => $rule->severity,
                    'observed_value' => $observedValue,
                    'threshold_value' => $thresholdValue,
                ],
                actorName: 'Circuit Breaker',
                tenantId: $tenantId,
                eventAt: $now,
            );

            return true;
        } catch (PlatformRateLimitException|PlatformSyncException $e) {
            $campaign->forceFill([
                'sync_state' => 'failed',
                'sync_error' => Str::limit($e->getMessage(), 490),
            ])->save();

            $this->auditLogger->log(
                module: 'automation',
                action: 'circuit_breaker_pause',
                auditableType: AdCampaign::class,
                auditableId: $campaign->id,
                before: $before,
                after: ($campaign->fresh() ?? $campaign)->toArray(),
                actorType: 'system',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: $tenantId,
                actor: $actor,
            );

            return false;
        }
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<int>  $entityIds
     */
    private function resolveLatestMetricDate(
        int $tenantId,
        array $targetAccountIds,
        string $entityType,
        array $entityIds,
    ): CarbonImmutable {
        $maxDate = $this->dataScopeResolver->withoutAdDataScope(static function () use ($tenantId, $targetAccountIds, $entityType, $entityIds): ?string {
            $query = AdDailyMetric::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('account_id', $targetAccountIds)
                ->where('entity_type', $entityType);

            if ($entityIds !== []) {
                $query->whereIn('entity_id', $entityIds);
            }

            $val = $query->max('metric_date');

            return is_string($val) && trim($val) !== '' ? trim($val) : null;
        });

        if ($maxDate !== null) {
            return CarbonImmutable::parse($maxDate, 'UTC')->startOfDay();
        }

        return CarbonImmutable::now('UTC')->startOfDay();
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<int>  $entityIds
     * @return array{cpc: string, spend: string, clicks: int}
     */
    private function aggregateCpcStats(
        int $tenantId,
        array $targetAccountIds,
        string $entityType,
        array $entityIds,
        string $fromDate,
        string $toDate,
        string $targetCurrency,
    ): array {
        $rows = $this->dataScopeResolver->withoutAdDataScope(
            static fn () => AdDailyMetric::query()
                ->select(['currency'])
                ->selectRaw('SUM(spend) AS spend_sum')
                ->selectRaw('SUM(clicks) AS clicks_sum')
                ->where('tenant_id', $tenantId)
                ->whereIn('account_id', $targetAccountIds)
                ->where('entity_type', $entityType)
                ->whereIn('entity_id', $entityIds)
                ->whereBetween('metric_date', [$fromDate, $toDate])
                ->groupBy(['currency'])
                ->get(),
        );

        $totalSpend = '0.0000';
        $totalClicks = 0;

        foreach ($rows as $row) {
            $totalClicks += (int) $row->clicks_sum;
            $converted = $this->safeConvert(
                (string) $row->spend_sum,
                strtoupper(trim((string) $row->currency)),
                $targetCurrency,
                $tenantId,
                $toDate,
                4,
            );
            $totalSpend = bcadd($totalSpend, $converted, 4);
        }

        return [
            'cpc' => $this->metricsCalculator->divide($totalSpend, (string) $totalClicks, 4),
            'spend' => $totalSpend,
            'clicks' => $totalClicks,
        ];
    }

    /**
     * @param  list<int>  $targetAccountIds
     * @param  list<int>  $entityIds
     * @return array{cvr: string, orders: int, clicks: int}
     */
    private function aggregateCvrStats(
        int $tenantId,
        array $targetAccountIds,
        string $entityType,
        array $entityIds,
        string $fromDate,
        string $toDate,
    ): array {
        $row = $this->dataScopeResolver->withoutAdDataScope(
            static fn () => AdDailyMetric::query()
                ->selectRaw('SUM(orders_14d) AS orders_sum')
                ->selectRaw('SUM(clicks) AS clicks_sum')
                ->where('tenant_id', $tenantId)
                ->whereIn('account_id', $targetAccountIds)
                ->where('entity_type', $entityType)
                ->whereIn('entity_id', $entityIds)
                ->whereBetween('metric_date', [$fromDate, $toDate])
                ->first(),
        );

        $orders = (int) ($row?->orders_sum ?? 0);
        $clicks = (int) ($row?->clicks_sum ?? 0);

        return [
            'cvr' => $this->metricsCalculator->divide(bcmul((string) $orders, '100', 4), (string) $clicks, 4),
            'orders' => $orders,
            'clicks' => $clicks,
        ];
    }

    private function safeConvert(
        string $amount,
        string $fromCurrency,
        string $toCurrency,
        int $tenantId,
        string $asOfDate,
        int $scale,
    ): string {
        $from = $fromCurrency !== '' ? $fromCurrency : 'USD';
        $to = $toCurrency !== '' ? $toCurrency : 'USD';

        if ($from === $to) {
            return $this->metricsCalculator->normalizeDecimal($amount, $scale);
        }

        foreach ([$asOfDate, null, '2099-12-31'] as $candidateDate) {
            try {
                return $this->currencyConverter->convert($amount, $from, $to, $tenantId, $candidateDate, $scale);
            } catch (RuntimeException) {
                // Try fallback effective dates
            }
        }

        return $this->metricsCalculator->normalizeDecimal($amount, $scale);
    }

    /**
     * @param  list<AdCampaign>  $campaignsToPause
     */
    private function resolvePrimaryAccountId(
        AlertRule $rule,
        ?int $filterAccountId,
        array $campaignsToPause,
    ): ?int {
        if ($rule->ad_account_id !== null) {
            return (int) $rule->ad_account_id;
        }

        if ($filterAccountId !== null) {
            return $filterAccountId;
        }

        $accountIds = array_values(array_unique(array_map(
            static fn (AdCampaign $c): int => (int) $c->ad_account_id,
            $campaignsToPause,
        )));

        return count($accountIds) === 1 ? $accountIds[0] : null;
    }

    private function buildAlertTitle(AlertRule $rule, string $observedValue, string $thresholdValue): string
    {
        return Str::limit(
            sprintf('[%s] %s (%s: %s >= %s)', strtoupper($rule->severity), $rule->name, $rule->metric_type, $observedValue, $thresholdValue),
            255,
            '',
        );
    }

    /**
     * @param  list<int>  $pausedCampaignIds
     */
    private function buildAlertMessage(
        AlertRule $rule,
        string $observedValue,
        string $thresholdValue,
        bool $circuitBreakerApplied,
        array $pausedCampaignIds,
        bool $dryRun,
    ): string {
        $unit = match ($rule->metric_type) {
            'burn_rate', 'cpc_spike', 'cvr_drop' => '%',
            default => '',
        };

        $base = sprintf(
            'Alert rule "%s" triggered on metric %s: observed %s%s (threshold %s%s, window %dh).',
            $rule->name,
            $rule->metric_type,
            $observedValue,
            $unit,
            $thresholdValue,
            $unit,
            (int) $rule->comparison_window_hours,
        );

        if ($circuitBreakerApplied) {
            $actionWord = $dryRun ? 'would pause' : 'paused';
            $base .= sprintf(
                ' Circuit breaker %s %d campaign(s): [%s].',
                $actionWord,
                count($pausedCampaignIds),
                implode(', ', $pausedCampaignIds),
            );
        }

        return $base;
    }
}
