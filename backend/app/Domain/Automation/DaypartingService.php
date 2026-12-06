<?php

declare(strict_types=1);

namespace App\Domain\Automation;

use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\EventAnnotationRecorder;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\DaypartingSchedule;
use App\Models\User;
use App\Support\MetricsCalculator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DaypartingService
{
    /**
     * @var list<string>
     */
    public const array SUPPORTED_TIMEZONES = [
        'America/Los_Angeles',
        'America/New_York',
    ];

    /**
     * @var list<string>
     */
    public const array SUPPORTED_MODES = [
        'bid_multiplier',
        'budget_pacing',
    ];

    /**
     * @var list<string>
     */
    public const array WEEKDAYS = [
        'mon',
        'tue',
        'wed',
        'thu',
        'fri',
        'sat',
        'sun',
    ];

    public function __construct(
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly WalmartRuleValidator $ruleValidator,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
    ) {}

    /**
     * @return list<string>
     */
    public function supportedTimezones(): array
    {
        /** @var mixed $configured */
        $configured = config('ad_platform.dayparting.supported_timezones', self::SUPPORTED_TIMEZONES);

        if (! is_array($configured) || $configured === []) {
            return self::SUPPORTED_TIMEZONES;
        }

        return array_values(array_map(static fn (mixed $tz): string => trim((string) $tz), $configured));
    }

    public function minMultiplier(): string
    {
        return $this->metricsCalculator->normalizeDecimal(
            (string) config('ad_platform.dayparting.min_multiplier', '0.1000'),
            4,
        );
    }

    public function maxMultiplier(): string
    {
        return $this->metricsCalculator->normalizeDecimal(
            (string) config('ad_platform.dayparting.max_multiplier', '3.0000'),
            4,
        );
    }

    public function validateTimezone(string $timezone): string
    {
        $trimmed = trim($timezone);
        $supported = $this->supportedTimezones();

        if (! in_array($trimmed, $supported, true)) {
            throw ValidationException::withMessages([
                'timezone' => [sprintf('Unsupported dayparting timezone "%s". Supported: %s.', $trimmed, implode(', ', $supported))],
            ]);
        }

        return $trimmed;
    }

    public function validateMode(string $mode): string
    {
        $trimmed = trim($mode);

        if (! in_array($trimmed, self::SUPPORTED_MODES, true)) {
            throw ValidationException::withMessages([
                'mode' => ['Unsupported dayparting mode. Supported: bid_multiplier, budget_pacing.'],
            ]);
        }

        return $trimmed;
    }

    public function resolveDayOfWeekIndex(int|string|null $dayOfWeek): ?int
    {
        if ($dayOfWeek === null || $dayOfWeek === '') {
            return null;
        }

        if (is_int($dayOfWeek) || (is_string($dayOfWeek) && ctype_digit(trim($dayOfWeek)))) {
            $index = (int) $dayOfWeek;
            if ($index >= 0 && $index <= 6) {
                return $index;
            }

            throw ValidationException::withMessages([
                'day_of_week' => ['day_of_week integer must be between 0 (Mon) and 6 (Sun).'],
            ]);
        }

        $normalized = strtolower(trim((string) $dayOfWeek));
        $aliasMap = [
            'mon' => 0,
            'monday' => 0,
            'tue' => 1,
            'tues' => 1,
            'tuesday' => 1,
            'wed' => 2,
            'wednesday' => 2,
            'thu' => 3,
            'thur' => 3,
            'thurs' => 3,
            'thursday' => 3,
            'fri' => 4,
            'friday' => 4,
            'sat' => 5,
            'saturday' => 5,
            'sun' => 6,
            'sunday' => 6,
        ];

        if (array_key_exists($normalized, $aliasMap)) {
            return $aliasMap[$normalized];
        }

        throw ValidationException::withMessages([
            'day_of_week' => ['Invalid day_of_week value. Expected 0..6 or mon..sun.'],
        ]);
    }

    /**
     * Normalize and validate a 7x24 hourly multiplier matrix.
     * Accepts [0..6][0..23] or ['mon' => [...24], ..., 'sun' => [...24]].
     *
     * @param  array<int|string, mixed>  $matrix
     * @return list<list<string>>
     */
    public function normalizeHourlyMatrix(array $matrix): array
    {
        if (count($matrix) !== 7) {
            throw ValidationException::withMessages([
                'hourly_matrix' => ['Hourly matrix must contain exactly 7 days (Mon..Sun or 0..6).'],
            ]);
        }

        $minMultiplier = $this->minMultiplier();
        $maxMultiplier = $this->maxMultiplier();

        $lowercaseKeys = [];
        foreach ($matrix as $key => $row) {
            $lowercaseKeys[strtolower(trim((string) $key))] = $row;
        }

        $isWeekdayMap = array_key_exists('mon', $lowercaseKeys);
        $normalized = [];

        for ($dayIndex = 0; $dayIndex < 7; $dayIndex++) {
            $lookupKey = $isWeekdayMap ? self::WEEKDAYS[$dayIndex] : (string) $dayIndex;

            if ($isWeekdayMap) {
                $row = $lowercaseKeys[$lookupKey] ?? null;
            } else {
                $row = $matrix[$dayIndex] ?? ($matrix[(string) $dayIndex] ?? null);
            }

            if (! is_array($row) || count($row) !== 24) {
                throw ValidationException::withMessages([
                    "hourly_matrix.{$lookupKey}" => [sprintf('Day "%s" must contain exactly 24 hourly multipliers.', $lookupKey)],
                ]);
            }

            $hours = [];
            for ($hour = 0; $hour < 24; $hour++) {
                $cell = $row[$hour] ?? ($row[(string) $hour] ?? null);
                if (! is_int($cell) && ! is_float($cell) && ! is_string($cell)) {
                    throw ValidationException::withMessages([
                        "hourly_matrix.{$lookupKey}.{$hour}" => ['Each hourly multiplier must be a valid decimal number.'],
                    ]);
                }

                try {
                    $normalizedCell = $this->metricsCalculator->normalizeDecimal($cell, 4);
                } catch (\InvalidArgumentException) {
                    throw ValidationException::withMessages([
                        "hourly_matrix.{$lookupKey}.{$hour}" => ['Each hourly multiplier must be a valid decimal number.'],
                    ]);
                }

                if (bccomp($normalizedCell, $minMultiplier, 4) < 0 || bccomp($normalizedCell, $maxMultiplier, 4) > 0) {
                    throw ValidationException::withMessages([
                        "hourly_matrix.{$lookupKey}.{$hour}" => [
                            sprintf(
                                'Multiplier %s at %s hour %02d must be between %s and %s.',
                                $normalizedCell,
                                $lookupKey,
                                $hour,
                                $minMultiplier,
                                $maxMultiplier,
                            ),
                        ],
                    ]);
                }

                $hours[] = $normalizedCell;
            }

            $normalized[] = $hours;
        }

        return $normalized;
    }

    public function syncCampaignFlag(AdCampaign $campaign): void
    {
        $hasEnabled = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): bool => DaypartingSchedule::withoutGlobalScopes()
                ->where('tenant_id', (int) $campaign->tenant_id)
                ->where('campaign_id', (int) $campaign->id)
                ->where('is_enabled', true)
                ->exists(),
        );

        $extra = is_array($campaign->extra_attributes) ? $campaign->extra_attributes : [];
        if (($extra['dayparting_enabled'] ?? null) === $hasEnabled) {
            return;
        }

        $extra['dayparting_enabled'] = $hasEnabled;
        $campaign->forceFill(['extra_attributes' => $extra])->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function applySchedule(
        DaypartingSchedule $schedule,
        ?int $dayOfWeek = null,
        ?int $hour = null,
        ?CarbonInterface $simulatedAt = null,
        bool $dryRun = false,
        bool $force = false,
        ?User $actor = null,
    ): array {
        $timezone = $this->validateTimezone((string) $schedule->timezone);
        $mode = $this->validateMode((string) $schedule->mode);
        $tenantId = (int) $schedule->tenant_id;

        $baseTime = $simulatedAt !== null
            ? CarbonImmutable::instance($simulatedAt)->setTimezone($timezone)
            : CarbonImmutable::now($timezone);

        if ($dayOfWeek !== null) {
            if ($dayOfWeek < 0 || $dayOfWeek > 6) {
                throw ValidationException::withMessages([
                    'day_of_week' => ['day_of_week must be between 0 (Mon) and 6 (Sun).'],
                ]);
            }
            $resolvedDay = $dayOfWeek;
            $targetDate = $baseTime->startOfWeek(CarbonInterface::MONDAY)->addDays($resolvedDay);
        } else {
            $resolvedDay = $baseTime->dayOfWeekIso - 1;
            $targetDate = $baseTime;
        }

        if ($hour !== null) {
            if ($hour < 0 || $hour > 23) {
                throw ValidationException::withMessages([
                    'hour' => ['hour must be between 0 and 23.'],
                ]);
            }
            $resolvedHour = $hour;
        } else {
            $resolvedHour = (int) $baseTime->hour;
        }

        $targetDateStr = $targetDate->format('Y-m-d');
        $hourKey = sprintf('%sT%02d@%s', $targetDateStr, $resolvedHour, $timezone);

        $minMultiplier = $this->minMultiplier();
        $maxMultiplier = $this->maxMultiplier();
        $rawMultiplier = $this->extractMultiplierFromMatrix(
            is_array($schedule->hourly_matrix) ? $schedule->hourly_matrix : [],
            $resolvedDay,
            $resolvedHour,
        );

        $appliedMultiplier = $rawMultiplier;
        $clamped = false;

        if (bccomp($appliedMultiplier, $minMultiplier, 4) < 0) {
            $appliedMultiplier = $minMultiplier;
            $clamped = true;
        } elseif (bccomp($appliedMultiplier, $maxMultiplier, 4) > 0) {
            $appliedMultiplier = $maxMultiplier;
            $clamped = true;
        }

        if (! $dryRun && ! $force && $schedule->last_applied_hour === $hourKey) {
            return [
                'schedule_id' => (int) $schedule->id,
                'campaign_id' => (int) $schedule->campaign_id,
                'mode' => $mode,
                'timezone' => $timezone,
                'day_of_week' => $resolvedDay,
                'hour' => $resolvedHour,
                'applied_hour' => $hourKey,
                'raw_multiplier' => $rawMultiplier,
                'applied_multiplier' => $appliedMultiplier,
                'clamped' => $clamped,
                'min_multiplier' => $minMultiplier,
                'max_multiplier' => $maxMultiplier,
                'affected_count' => 0,
                'before_daily_budget' => null,
                'after_daily_budget' => null,
                'changes' => [],
                'skipped' => true,
                'reason' => 'already_applied_for_hour',
                'dry_run' => false,
                'applied_at' => $schedule->last_applied_at?->utc()->toIso8601ZuluString(),
                'schedule' => $schedule,
            ];
        }

        /** @var AdCampaign|null $campaign */
        $campaign = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdCampaign => AdCampaign::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->find((int) $schedule->campaign_id),
        );

        if (! $campaign instanceof AdCampaign) {
            throw (new ModelNotFoundException)->setModel(AdCampaign::class, [(int) $schedule->campaign_id]);
        }

        return $this->tenantContext->runInTenant($tenantId, function () use (
            $schedule,
            $campaign,
            $tenantId,
            $mode,
            $timezone,
            $resolvedDay,
            $resolvedHour,
            $hourKey,
            $rawMultiplier,
            $appliedMultiplier,
            $clamped,
            $minMultiplier,
            $maxMultiplier,
            $dryRun,
            $force,
            $actor,
        ): array {
            $now = Carbon::now('UTC');
            $idempotencyBase = sprintf(
                'dayparting:%d:%s:%s',
                (int) $schedule->id,
                $hourKey,
                $force ? (string) Str::uuid() : 'apply',
            );

            if ($mode === 'budget_pacing') {
                return $this->applyBudgetPacing(
                    schedule: $schedule,
                    campaign: $campaign,
                    tenantId: $tenantId,
                    timezone: $timezone,
                    resolvedDay: $resolvedDay,
                    resolvedHour: $resolvedHour,
                    hourKey: $hourKey,
                    rawMultiplier: $rawMultiplier,
                    appliedMultiplier: $appliedMultiplier,
                    clamped: $clamped,
                    minMultiplier: $minMultiplier,
                    maxMultiplier: $maxMultiplier,
                    dryRun: $dryRun,
                    idempotencyKey: $idempotencyBase,
                    now: $now,
                    actor: $actor,
                );
            }

            return $this->applyBidMultiplier(
                schedule: $schedule,
                campaign: $campaign,
                tenantId: $tenantId,
                timezone: $timezone,
                resolvedDay: $resolvedDay,
                resolvedHour: $resolvedHour,
                hourKey: $hourKey,
                rawMultiplier: $rawMultiplier,
                appliedMultiplier: $appliedMultiplier,
                clamped: $clamped,
                minMultiplier: $minMultiplier,
                maxMultiplier: $maxMultiplier,
                dryRun: $dryRun,
                idempotencyKey: $idempotencyBase,
                now: $now,
                actor: $actor,
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function applyBudgetPacing(
        DaypartingSchedule $schedule,
        AdCampaign $campaign,
        int $tenantId,
        string $timezone,
        int $resolvedDay,
        int $resolvedHour,
        string $hourKey,
        string $rawMultiplier,
        string $appliedMultiplier,
        bool $clamped,
        string $minMultiplier,
        string $maxMultiplier,
        bool $dryRun,
        string $idempotencyKey,
        Carbon $now,
        ?User $actor,
    ): array {
        $baseBudget = $schedule->base_daily_budget !== null
            ? $this->metricsCalculator->normalizeDecimal((string) $schedule->base_daily_budget, 2)
            : $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2);

        $beforeBudget = $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2);
        $rawProduct = bcmul($baseBudget, $appliedMultiplier, 6);
        $computedBudget = $this->metricsCalculator->roundHalfUp($rawProduct, 2);

        $minDailyFloor = $this->resolveMinDailyBudget($campaign->campaign_type, $tenantId);
        $newBudget = $computedBudget;
        $budgetClamped = false;
        $clampReasons = [];

        if (bccomp($newBudget, $minDailyFloor, 2) < 0) {
            $newBudget = $minDailyFloor;
            $budgetClamped = true;
            $clampReasons[] = 'min_daily_budget_floor';
        }

        if ($campaign->total_budget !== null) {
            $totalBudget = $this->metricsCalculator->normalizeDecimal((string) $campaign->total_budget, 2);
            if (bccomp($newBudget, $totalBudget, 2) > 0) {
                $newBudget = $totalBudget;
                $budgetClamped = true;
                $clampReasons[] = 'total_budget_cap';
            }
        }

        $changes = [
            [
                'entity_type' => 'campaign',
                'entity_id' => (int) $campaign->id,
                'name' => $campaign->name,
                'field' => 'daily_budget',
                'base_value' => $baseBudget,
                'before_value' => $beforeBudget,
                'after_value' => $newBudget,
                'clamped' => $budgetClamped,
                'clamp_reasons' => $clampReasons,
                'min_daily_budget' => $minDailyFloor,
                'total_budget' => $campaign->total_budget !== null
                    ? $this->metricsCalculator->normalizeDecimal((string) $campaign->total_budget, 2)
                    : null,
            ],
        ];

        if (! $dryRun) {
            $beforeSnapshot = $campaign->toArray();

            $syncResult = $this->adapter->syncEntity(
                entityType: 'campaign',
                adAccountId: (int) $campaign->ad_account_id,
                payload: [
                    'id' => (int) $campaign->id,
                    'external_id' => $campaign->external_id,
                    'daily_budget' => $newBudget,
                ],
                idempotencyKey: $idempotencyKey,
            );

            $campaign->forceFill([
                'daily_budget' => $newBudget,
                'sync_state' => 'synced',
                'sync_error' => null,
                'last_synced_at' => $now,
                'external_updated_at' => $now,
            ])->save();

            $freshCampaign = $campaign->fresh() ?? $campaign;

            $this->auditLogger->log(
                module: 'automation',
                action: 'dayparting_budget_pacing',
                auditableType: AdCampaign::class,
                auditableId: $campaign->id,
                before: $beforeSnapshot,
                after: $freshCampaign->toArray(),
                actorType: 'rule',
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
                    'Dayparting budget pacing x%s -> $%s on "%s"',
                    $appliedMultiplier,
                    $newBudget,
                    Str::limit($campaign->name, 60),
                ),
                detail: [
                    'schedule_id' => (int) $schedule->id,
                    'mode' => 'budget_pacing',
                    'applied_hour' => $hourKey,
                    'raw_multiplier' => $rawMultiplier,
                    'applied_multiplier' => $appliedMultiplier,
                    'base_daily_budget' => $baseBudget,
                    'before_daily_budget' => $beforeBudget,
                    'after_daily_budget' => $newBudget,
                    'budget_clamped' => $budgetClamped,
                ],
                actorName: $actor?->name ?? 'Dayparting Engine',
                tenantId: $tenantId,
                eventAt: $now,
                timezone: $timezone,
            );

            $schedule->forceFill([
                'base_daily_budget' => $baseBudget,
                'last_applied_hour' => $hourKey,
                'last_applied_at' => $now,
                'last_applied_multiplier' => $appliedMultiplier,
            ])->save();
        }

        $freshSchedule = $dryRun ? $schedule : ($schedule->fresh(['adAccount', 'campaign']) ?? $schedule);

        return [
            'schedule_id' => (int) $schedule->id,
            'campaign_id' => (int) $campaign->id,
            'mode' => 'budget_pacing',
            'timezone' => $timezone,
            'day_of_week' => $resolvedDay,
            'hour' => $resolvedHour,
            'applied_hour' => $hourKey,
            'raw_multiplier' => $rawMultiplier,
            'applied_multiplier' => $appliedMultiplier,
            'clamped' => $clamped,
            'budget_clamped' => $budgetClamped,
            'min_multiplier' => $minMultiplier,
            'max_multiplier' => $maxMultiplier,
            'affected_count' => 1,
            'before_daily_budget' => $beforeBudget,
            'after_daily_budget' => $newBudget,
            'changes' => $changes,
            'skipped' => false,
            'dry_run' => $dryRun,
            'applied_at' => $dryRun ? null : $now->toIso8601ZuluString(),
            'schedule' => $freshSchedule,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyBidMultiplier(
        DaypartingSchedule $schedule,
        AdCampaign $campaign,
        int $tenantId,
        string $timezone,
        int $resolvedDay,
        int $resolvedHour,
        string $hourKey,
        string $rawMultiplier,
        string $appliedMultiplier,
        bool $clamped,
        string $minMultiplier,
        string $maxMultiplier,
        bool $dryRun,
        string $idempotencyKey,
        Carbon $now,
        ?User $actor,
    ): array {
        $existingSnapshot = is_array($schedule->base_bid_snapshot) ? $schedule->base_bid_snapshot : [];
        $groupSnapshot = is_array($existingSnapshot['ad_groups'] ?? null) ? $existingSnapshot['ad_groups'] : [];
        $keywordSnapshot = is_array($existingSnapshot['keywords'] ?? null) ? $existingSnapshot['keywords'] : [];

        /** @var list<AdGroup> $adGroups */
        $adGroups = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdGroup::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('campaign_id', (int) $campaign->id)
                ->where('status', 'enabled')
                ->orderBy('id')
                ->get()
                ->all(),
        );

        /** @var list<AdKeyword> $keywords */
        $keywords = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): array => AdKeyword::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('campaign_id', (int) $campaign->id)
                ->where('status', 'enabled')
                ->orderBy('id')
                ->get()
                ->all(),
        );

        $minBidFloor = $this->resolveMinBid($campaign->campaign_type, $campaign->targeting_type, $tenantId);

        $changes = [];
        $groupUpdates = [];
        $keywordUpdates = [];

        foreach ($adGroups as $group) {
            $idKey = (string) $group->id;
            $rawBase = $groupSnapshot[$idKey] ?? $groupSnapshot[(int) $group->id] ?? $group->default_bid;
            $baseBid = $this->metricsCalculator->normalizeDecimal((string) $rawBase, 4);
            $groupSnapshot[$idKey] = $baseBid;

            $beforeBid = $this->metricsCalculator->normalizeDecimal((string) $group->default_bid, 4);
            $computedBid = $this->metricsCalculator->roundHalfUp(bcmul($baseBid, $appliedMultiplier, 8), 4);
            $newBid = bccomp($computedBid, $minBidFloor, 4) < 0 ? $minBidFloor : $computedBid;
            $bidClamped = bccomp($newBid, $computedBid, 4) !== 0;

            $groupUpdates[] = [
                'model' => $group,
                'before_bid' => $beforeBid,
                'after_bid' => $newBid,
            ];

            $changes[] = [
                'entity_type' => 'ad_group',
                'entity_id' => (int) $group->id,
                'name' => $group->name,
                'field' => 'default_bid',
                'base_value' => $baseBid,
                'before_value' => $beforeBid,
                'after_value' => $newBid,
                'clamped' => $bidClamped,
                'min_bid_floor' => $minBidFloor,
            ];
        }

        foreach ($keywords as $keyword) {
            $idKey = (string) $keyword->id;
            $rawBase = $keywordSnapshot[$idKey] ?? $keywordSnapshot[(int) $keyword->id] ?? $keyword->bid;
            $baseBid = $this->metricsCalculator->normalizeDecimal((string) $rawBase, 4);
            $keywordSnapshot[$idKey] = $baseBid;

            $beforeBid = $this->metricsCalculator->normalizeDecimal((string) $keyword->bid, 4);
            $computedBid = $this->metricsCalculator->roundHalfUp(bcmul($baseBid, $appliedMultiplier, 8), 4);
            $newBid = bccomp($computedBid, $minBidFloor, 4) < 0 ? $minBidFloor : $computedBid;
            $bidClamped = bccomp($newBid, $computedBid, 4) !== 0;

            $keywordUpdates[] = [
                'model' => $keyword,
                'before_bid' => $beforeBid,
                'after_bid' => $newBid,
            ];

            $changes[] = [
                'entity_type' => 'keyword',
                'entity_id' => (int) $keyword->id,
                'name' => $keyword->keyword_text,
                'field' => 'bid',
                'base_value' => $baseBid,
                'before_value' => $beforeBid,
                'after_value' => $newBid,
                'clamped' => $bidClamped,
                'min_bid_floor' => $minBidFloor,
            ];
        }

        if (! $dryRun) {
            $totalLatencyMs = 0;

            if ($groupUpdates !== []) {
                $groupOps = array_map(
                    static fn (array $entry): array => [
                        'id' => (int) $entry['model']->id,
                        'external_id' => $entry['model']->external_id,
                        'changes' => ['default_bid' => $entry['after_bid']],
                    ],
                    $groupUpdates,
                );

                $groupSync = $this->adapter->batchSync(
                    entityType: 'ad_groups',
                    adAccountId: (int) $campaign->ad_account_id,
                    operations: $groupOps,
                    idempotencyKey: "{$idempotencyKey}:ad_groups",
                );
                $totalLatencyMs += $groupSync->latencyMs;

                foreach ($groupUpdates as $entry) {
                    /** @var AdGroup $group */
                    $group = $entry['model'];
                    $group->forceFill([
                        'default_bid' => $entry['after_bid'],
                        'sync_state' => 'synced',
                        'sync_error' => null,
                    ])->save();
                }
            }

            if ($keywordUpdates !== []) {
                $keywordOps = array_map(
                    static fn (array $entry): array => [
                        'id' => (int) $entry['model']->id,
                        'external_id' => $entry['model']->external_id,
                        'changes' => ['bid' => $entry['after_bid']],
                    ],
                    $keywordUpdates,
                );

                $keywordSync = $this->adapter->batchSync(
                    entityType: 'keywords',
                    adAccountId: (int) $campaign->ad_account_id,
                    operations: $keywordOps,
                    idempotencyKey: "{$idempotencyKey}:keywords",
                );
                $totalLatencyMs += $keywordSync->latencyMs;

                foreach ($keywordUpdates as $entry) {
                    /** @var AdKeyword $keyword */
                    $keyword = $entry['model'];
                    $keyword->forceFill([
                        'bid' => $entry['after_bid'],
                        'sync_state' => 'synced',
                        'sync_error' => null,
                    ])->save();
                }
            }

            $beforeBids = array_map(
                static fn (array $c): array => [
                    'entity_type' => $c['entity_type'],
                    'entity_id' => $c['entity_id'],
                    'bid' => $c['before_value'],
                ],
                $changes,
            );

            $afterBids = array_map(
                static fn (array $c): array => [
                    'entity_type' => $c['entity_type'],
                    'entity_id' => $c['entity_id'],
                    'bid' => $c['after_value'],
                ],
                $changes,
            );

            $this->auditLogger->log(
                module: 'automation',
                action: 'dayparting_bid_multiplier',
                auditableType: AdCampaign::class,
                auditableId: $campaign->id,
                before: ['bids' => $beforeBids],
                after: [
                    'applied_hour' => $hourKey,
                    'applied_multiplier' => $appliedMultiplier,
                    'affected_count' => count($changes),
                    'bids' => $afterBids,
                ],
                actorType: 'rule',
                executionStatus: 'success',
                apiLatencyMs: $totalLatencyMs > 0 ? $totalLatencyMs : null,
                tenantId: $tenantId,
                actor: $actor,
            );

            $this->annotationRecorder->record(
                accountId: (int) $campaign->ad_account_id,
                entityType: 'campaign',
                entityId: $campaign->id,
                eventType: 'rule_executed',
                title: sprintf(
                    'Dayparting bid multiplier x%s (%d entities) on "%s"',
                    $appliedMultiplier,
                    count($changes),
                    Str::limit($campaign->name, 60),
                ),
                detail: [
                    'schedule_id' => (int) $schedule->id,
                    'mode' => 'bid_multiplier',
                    'applied_hour' => $hourKey,
                    'raw_multiplier' => $rawMultiplier,
                    'applied_multiplier' => $appliedMultiplier,
                    'affected_count' => count($changes),
                ],
                actorName: $actor?->name ?? 'Dayparting Engine',
                tenantId: $tenantId,
                eventAt: $now,
                timezone: $timezone,
            );

            $schedule->forceFill([
                'base_bid_snapshot' => [
                    'ad_groups' => $groupSnapshot,
                    'keywords' => $keywordSnapshot,
                ],
                'last_applied_hour' => $hourKey,
                'last_applied_at' => $now,
                'last_applied_multiplier' => $appliedMultiplier,
            ])->save();
        }

        $freshSchedule = $dryRun ? $schedule : ($schedule->fresh(['adAccount', 'campaign']) ?? $schedule);

        return [
            'schedule_id' => (int) $schedule->id,
            'campaign_id' => (int) $campaign->id,
            'mode' => 'bid_multiplier',
            'timezone' => $timezone,
            'day_of_week' => $resolvedDay,
            'hour' => $resolvedHour,
            'applied_hour' => $hourKey,
            'raw_multiplier' => $rawMultiplier,
            'applied_multiplier' => $appliedMultiplier,
            'clamped' => $clamped,
            'min_multiplier' => $minMultiplier,
            'max_multiplier' => $maxMultiplier,
            'affected_count' => count($changes),
            'before_daily_budget' => null,
            'after_daily_budget' => null,
            'changes' => $changes,
            'skipped' => false,
            'dry_run' => $dryRun,
            'applied_at' => $dryRun ? null : $now->toIso8601ZuluString(),
            'schedule' => $freshSchedule,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $matrix
     */
    private function extractMultiplierFromMatrix(array $matrix, int $dayOfWeek, int $hour): string
    {
        $lowercaseKeys = [];
        foreach ($matrix as $key => $row) {
            $lowercaseKeys[strtolower(trim((string) $key))] = $row;
        }

        $weekdayKey = self::WEEKDAYS[$dayOfWeek] ?? 'mon';
        $row = $matrix[$dayOfWeek]
            ?? ($matrix[(string) $dayOfWeek] ?? ($lowercaseKeys[$weekdayKey] ?? null));

        if (! is_array($row)) {
            return '1.0000';
        }

        $rawValue = $row[$hour] ?? ($row[(string) $hour] ?? '1.0000');

        if (! is_int($rawValue) && ! is_float($rawValue) && ! is_string($rawValue)) {
            return '1.0000';
        }

        try {
            return $this->metricsCalculator->normalizeDecimal($rawValue, 4);
        } catch (\InvalidArgumentException) {
            return '1.0000';
        }
    }

    private function resolveMinDailyBudget(string $campaignType, int $tenantId): string
    {
        $thresholds = $this->ruleValidator->resolveThresholds($tenantId);

        $raw = match (strtolower(trim($campaignType))) {
            'sp', 'sponsored_products' => $thresholds['sp_min_daily_budget'] ?? '10.00',
            'sb', 'sponsored_brands' => $thresholds['sb_min_daily_budget'] ?? '50.00',
            'sv', 'sponsored_videos' => $thresholds['sv_min_daily_budget'] ?? $thresholds['sb_min_daily_budget'] ?? '50.00',
            'dss' => '1.00',
            default => '10.00',
        };

        return $this->metricsCalculator->normalizeDecimal($raw, 2);
    }

    private function resolveMinBid(string $campaignType, string $targetingType, int $tenantId): string
    {
        $thresholds = $this->ruleValidator->resolveThresholds($tenantId);
        $normalizedType = strtolower(trim($campaignType));
        $normalizedTargeting = strtolower(trim($targetingType));

        $raw = match ($normalizedType) {
            'sp', 'sponsored_products' => match ($normalizedTargeting) {
                'auto' => $thresholds['sp_auto_min_bid'] ?? '0.2000',
                default => $thresholds['sp_manual_min_bid'] ?? '0.3000',
            },
            'sb', 'sponsored_brands' => $thresholds['sb_min_bid'] ?? '0.5000',
            'sv', 'sponsored_videos' => $thresholds['sv_min_bid'] ?? '0.5000',
            'dss' => '0.0100',
            default => '0.3000',
        };

        return $this->metricsCalculator->normalizeDecimal($raw, 4);
    }
}
