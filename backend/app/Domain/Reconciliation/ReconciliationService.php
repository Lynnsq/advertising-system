<?php

declare(strict_types=1);

namespace App\Domain\Reconciliation;

use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\EventAnnotationRecorder;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Resources\Reconciliation\ReconciliationLogResource;
use App\Http\Resources\Tasks\AsyncTaskResource;
use App\Jobs\RunReconciliationJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\AsyncTask;
use App\Models\DssLineItem;
use App\Models\ReconciliationLog;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use App\Support\MetricsCalculator;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class ReconciliationService
{
    /**
     * @var array<string, list<string>>
     */
    private const array WRITABLE_FIELDS = [
        'campaign' => ['name', 'status', 'daily_budget', 'total_budget'],
        'ad_group' => ['name', 'status', 'default_bid'],
        'keyword' => ['keyword_text', 'status', 'bid'],
        'dss_line_item' => ['name', 'status', 'cpm_bid', 'budget'],
    ];

    /**
     * @var list<string>
     */
    private const array SCALE_2_FIELDS = ['daily_budget', 'total_budget', 'budget'];

    /**
     * @var list<string>
     */
    private const array SCALE_4_FIELDS = ['default_bid', 'bid', 'cpm_bid'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{http_status: int, data: array<string, mixed>}
     */
    public function run(User $actor, array $params): array
    {
        $syncMode = strtolower(trim((string) ($params['sync_mode'] ?? 'incremental')));
        if ($syncMode === '') {
            $syncMode = 'incremental';
        }
        if (! in_array($syncMode, ['incremental', 'full'], true)) {
            throw ValidationException::withMessages([
                'sync_mode' => ['Sync mode must be incremental or full.'],
            ]);
        }

        $tenantId = $this->tenantContext->tenantId() ?? ($actor->tenant_id !== null ? (int) $actor->tenant_id : null);
        if ($tenantId === null || $tenantId <= 0) {
            throw ValidationException::withMessages([
                'tenant_id' => ['Tenant context is required for reconciliation.'],
            ]);
        }

        return $this->tenantContext->runInTenant($tenantId, function () use ($actor, $params, $syncMode, $tenantId): array {
            $adAccountId = isset($params['ad_account_id']) && $params['ad_account_id'] !== null && $params['ad_account_id'] !== ''
                ? (int) $params['ad_account_id']
                : null;

            if ($adAccountId !== null) {
                /** @var AdAccount|null $account */
                $account = $this->dataScopeResolver->withoutAdDataScope(
                    static fn (): ?AdAccount => AdAccount::query()->find($adAccountId),
                );

                if (! $account instanceof AdAccount) {
                    throw (new ModelNotFoundException)->setModel(AdAccount::class, [$adAccountId]);
                }

                if (! $this->scopeGuard->allowsAdAccount($actor, $account)) {
                    throw new AccessDeniedHttpException('Insufficient data scope for the selected ad account.');
                }

                $accounts = new EloquentCollection([$account]);
            } else {
                /** @var EloquentCollection<int, AdAccount> $accounts */
                $accounts = AdAccount::query()
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->get()
                    ->filter(fn (AdAccount $account): bool => $this->scopeGuard->allowsAdAccount($actor, $account))
                    ->values();
            }

            $async = filter_var($params['async'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $forceSync = filter_var($params['sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $simulatedChanges = is_array($params['simulated_changes'] ?? null)
                ? $params['simulated_changes']
                : null;

            if ($async || ($syncMode === 'full' && $accounts->count() > 3 && ! $forceSync)) {
                $accountIds = $accounts
                    ->map(static fn (AdAccount $account): int => (int) $account->id)
                    ->values()
                    ->all();

                $rawIdempotencyKey = $params['idempotency_key'] ?? null;
                $hasExplicitIdempotencyKey = is_string($rawIdempotencyKey) && trim($rawIdempotencyKey) !== '';
                $idempotencyKey = $hasExplicitIdempotencyKey
                    ? mb_substr(trim($rawIdempotencyKey), 0, 128)
                    : (string) Str::uuid();

                if ($hasExplicitIdempotencyKey) {
                    $existingTask = AsyncTask::query()
                        ->with([
                            'user' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)->withTrashed(),
                        ])
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existingTask instanceof AsyncTask) {
                        return [
                            'http_status' => 202,
                            'data' => [
                                'mode' => 'async',
                                'task_id' => (int) $existingTask->id,
                                'task' => (new AsyncTaskResource($existingTask))->resolve(),
                                'logs' => [],
                            ],
                        ];
                    }
                }

                $payload = [
                    'sync_mode' => $syncMode,
                    'ad_account_ids' => $accountIds,
                    'simulated_changes' => $simulatedChanges,
                ];

                if (isset($params['fault']) && is_string($params['fault']) && trim($params['fault']) !== '') {
                    $payload['fault'] = trim($params['fault']);
                }

                /** @var AsyncTask $task */
                $task = AsyncTask::query()->create([
                    'tenant_id' => $tenantId,
                    'user_id' => (int) $actor->id,
                    'task_type' => 'reconciliation',
                    'format' => null,
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'pending',
                    'progress' => 0,
                    'total_rows' => $accounts->count(),
                    'processed_rows' => 0,
                    'payload' => $payload,
                ]);

                RunReconciliationJob::dispatch((int) $task->id)->onQueue('sync');

                $task->load([
                    'user' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)->withTrashed(),
                ]);

                return [
                    'http_status' => 202,
                    'data' => [
                        'mode' => 'async',
                        'task_id' => (int) $task->id,
                        'task' => (new AsyncTaskResource($task))->resolve(),
                        'logs' => [],
                    ],
                ];
            }

            $options = [];
            if ($simulatedChanges !== null) {
                $options['simulated_changes'] = $simulatedChanges;
            }
            if (isset($params['fault']) && is_string($params['fault']) && trim($params['fault']) !== '') {
                $options['fault'] = trim($params['fault']);
            }
            if (array_key_exists('skip_rate_limit', $params)) {
                $options['skip_rate_limit'] = (bool) $params['skip_rate_limit'];
            }

            $logs = [];
            $externalChangesCount = 0;
            $overwrittenCount = 0;

            foreach ($accounts as $account) {
                $log = $this->reconcileAccount($account, $syncMode, $actor, $options);
                $logs[] = $log;
                $externalChangesCount += (int) $log->external_changes_count;
                $overwrittenCount += (int) $log->overwritten_count;
            }

            return [
                'http_status' => 200,
                'data' => [
                    'mode' => 'sync',
                    'logs' => ReconciliationLogResource::collection($logs)->resolve(),
                    'summary' => [
                        'accounts_count' => count($logs),
                        'external_changes_count' => $externalChangesCount,
                        'overwritten_count' => $overwrittenCount,
                    ],
                ],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function reconcileAccount(
        AdAccount $account,
        string $syncMode = 'incremental',
        ?User $actor = null,
        array $options = [],
    ): ReconciliationLog {
        $normalizedSyncMode = strtolower(trim($syncMode)) === 'full' ? 'full' : 'incremental';
        $tenantId = (int) $account->tenant_id;

        return $this->tenantContext->runInTenant($tenantId, function () use ($account, $normalizedSyncMode, $tenantId, $options): ReconciliationLog {
            return $this->dataScopeResolver->withoutAdDataScope(function () use ($account, $normalizedSyncMode, $tenantId, $options): ReconciliationLog {
                $startedAt = Carbon::now('UTC');

                /** @var ReconciliationLog $log */
                $log = ReconciliationLog::query()->create([
                    'tenant_id' => $tenantId,
                    'ad_account_id' => (int) $account->id,
                    'sync_mode' => $normalizedSyncMode,
                    'external_changes_count' => 0,
                    'overwritten_count' => 0,
                    'conflicts' => [],
                    'status' => 'running',
                    'started_at' => $startedAt,
                ]);

                try {
                    $localSnapshot = $this->buildLocalSnapshot((int) $account->id);
                    $externalChanges = $this->adapter->fetchExternalChanges(
                        adAccountId: (int) $account->id,
                        syncMode: $normalizedSyncMode,
                        localSnapshot: $localSnapshot,
                        options: $options,
                    );

                    $now = Carbon::now('UTC');
                    $nowIso = $this->formatCarbonIso($now);
                    $overwrittenCount = 0;
                    $conflicts = [];

                    foreach ($externalChanges as $changeItem) {
                        if (! is_array($changeItem)) {
                            continue;
                        }

                        $entityType = $this->normalizeEntityType((string) ($changeItem['entity_type'] ?? ''));
                        if (! array_key_exists($entityType, self::WRITABLE_FIELDS)) {
                            continue;
                        }

                        $rawEntityId = isset($changeItem['entity_id']) && is_numeric($changeItem['entity_id'])
                            ? (int) $changeItem['entity_id']
                            : null;
                        $rawExternalId = isset($changeItem['external_id']) && is_string($changeItem['external_id']) && trim($changeItem['external_id']) !== ''
                            ? trim($changeItem['external_id'])
                            : null;

                        $model = $this->resolveTargetModel(
                            adAccountId: (int) $account->id,
                            entityType: $entityType,
                            entityId: $rawEntityId,
                            externalId: $rawExternalId,
                        );

                        if (! $model instanceof Model) {
                            continue;
                        }

                        $localExtUpdatedAt = $this->resolveLocalExternalUpdatedAt($model);
                        $extUpdatedAt = $this->parseUtcCarbon($changeItem['external_updated_at'] ?? null) ?? $now;

                        if ($localExtUpdatedAt !== null && ! $extUpdatedAt->gt($localExtUpdatedAt) && $normalizedSyncMode !== 'full') {
                            continue;
                        }

                        $rawChanges = is_array($changeItem['changes'] ?? null) ? $changeItem['changes'] : [];
                        $fieldDiffs = $this->computeFieldDiffs($model, $entityType, $rawChanges);
                        if ($fieldDiffs === []) {
                            continue;
                        }

                        $before = $model->toArray();
                        $beforeSummary = [];
                        $afterSummary = [];
                        $updates = [];

                        foreach ($fieldDiffs as $field => $diff) {
                            $updates[$field] = $diff['external_value'];
                            $beforeSummary[$field] = $diff['local_value'];
                            $afterSummary[$field] = $diff['external_value'];
                        }

                        $extUpdatedAtIso = $this->formatCarbonIso($extUpdatedAt);
                        $localUpdatedAtIso = $model->getAttribute('updated_at') instanceof CarbonInterface
                            ? $this->formatCarbonIso(Carbon::instance($model->getAttribute('updated_at'))->utc())
                            : ($localExtUpdatedAt !== null ? $this->formatCarbonIso($localExtUpdatedAt) : null);

                        $extra = is_array($model->getAttribute('extra_attributes'))
                            ? $model->getAttribute('extra_attributes')
                            : [];
                        $extra['externally_modified'] = true;
                        $extra['external_updated_at'] = $extUpdatedAtIso;
                        $extra['last_reconciled_at'] = $nowIso;
                        $extra['last_reconciliation_log_id'] = (int) $log->id;
                        $extra['external_change_summary'] = [
                            'fields' => array_keys($fieldDiffs),
                            'before' => $beforeSummary,
                            'after' => $afterSummary,
                            'detected_at' => $nowIso,
                        ];

                        $updates['sync_state'] = 'synced';
                        $updates['sync_error'] = null;
                        $updates['extra_attributes'] = $extra;

                        if (in_array('last_synced_at', $model->getFillable(), true)) {
                            $updates['last_synced_at'] = $now;
                        }
                        if (in_array('external_updated_at', $model->getFillable(), true)) {
                            $updates['external_updated_at'] = $extUpdatedAt;
                        }

                        $model->forceFill($updates)->save();
                        $fresh = $model->fresh() ?? $model;
                        $overwrittenCount++;

                        $entityName = $this->resolveEntityName($fresh);

                        foreach ($fieldDiffs as $field => $diff) {
                            $conflicts[] = [
                                'entity_type' => $entityType,
                                'entity_id' => (int) $fresh->getKey(),
                                'external_id' => $fresh->getAttribute('external_id'),
                                'entity_name' => $entityName,
                                'field' => $field,
                                'local_value' => $diff['local_value'],
                                'external_value' => $diff['external_value'],
                                'local_updated_at' => $localUpdatedAtIso,
                                'external_updated_at' => $extUpdatedAtIso,
                                'resolution' => 'external_overwrote_local',
                            ];
                        }

                        $this->auditLogger->log(
                            module: 'reconciliation',
                            action: "reconcile_{$entityType}_overwrite",
                            auditableType: $model::class,
                            auditableId: $model->getKey(),
                            before: $before,
                            after: $fresh->toArray(),
                            actorType: 'external_sync',
                            executionStatus: 'success',
                            tenantId: $tenantId,
                            actor: null,
                        );

                        $this->annotationRecorder->record(
                            accountId: (int) $account->id,
                            entityType: $entityType,
                            entityId: (int) $fresh->getKey(),
                            eventType: 'external_sync',
                            title: Str::limit(
                                sprintf('Walmart Ad Center updated %s "%s"', $entityType, $entityName),
                                250,
                                '',
                            ),
                            detail: [
                                'reconciliation_log_id' => (int) $log->id,
                                'before' => $beforeSummary,
                                'after' => $afterSummary,
                            ],
                            actorName: 'Walmart Ad Center Sync',
                            tenantId: $tenantId,
                            eventAt: $now,
                        );
                    }

                    $account->forceFill([
                        'sync_status' => 'synced',
                        'last_synced_at' => $now,
                    ])->save();

                    $log->forceFill([
                        'external_changes_count' => count($externalChanges),
                        'overwritten_count' => $overwrittenCount,
                        'conflicts' => $conflicts,
                        'status' => 'completed',
                        'error_message' => null,
                        'finished_at' => Carbon::now('UTC'),
                    ])->save();

                    return $log->fresh('adAccount') ?? $log;
                } catch (Throwable $e) {
                    $account->forceFill([
                        'sync_status' => 'error',
                    ])->save();

                    $log->forceFill([
                        'status' => 'failed',
                        'error_message' => Str::limit($e->getMessage(), 2000),
                        'finished_at' => Carbon::now('UTC'),
                    ])->save();

                    throw $e;
                }
            });
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildLocalSnapshot(int $adAccountId): array
    {
        $snapshot = [];

        $campaigns = AdCampaign::query()
            ->where('ad_account_id', $adAccountId)
            ->where('status', '!=', 'ended')
            ->orderBy('id')
            ->get();

        foreach ($campaigns as $campaign) {
            $snapshot[] = [
                'entity_type' => 'campaign',
                'entity_id' => (int) $campaign->id,
                'external_id' => $campaign->external_id,
                'name' => $campaign->name,
                'status' => $campaign->status,
                'daily_budget' => (string) $campaign->daily_budget,
                'total_budget' => $campaign->total_budget !== null ? (string) $campaign->total_budget : null,
                'external_updated_at' => $this->resolveLocalExternalUpdatedAtIso($campaign),
            ];
        }

        $adGroups = AdGroup::query()
            ->where('ad_account_id', $adAccountId)
            ->where('status', '!=', 'ended')
            ->orderBy('id')
            ->get();

        foreach ($adGroups as $adGroup) {
            $snapshot[] = [
                'entity_type' => 'ad_group',
                'entity_id' => (int) $adGroup->id,
                'external_id' => $adGroup->external_id,
                'name' => $adGroup->name,
                'status' => $adGroup->status,
                'default_bid' => (string) $adGroup->default_bid,
                'external_updated_at' => $this->resolveLocalExternalUpdatedAtIso($adGroup),
            ];
        }

        $keywords = AdKeyword::query()
            ->where('ad_account_id', $adAccountId)
            ->where('status', '!=', 'ended')
            ->orderBy('id')
            ->get();

        foreach ($keywords as $keyword) {
            $snapshot[] = [
                'entity_type' => 'keyword',
                'entity_id' => (int) $keyword->id,
                'external_id' => $keyword->external_id,
                'name' => $keyword->keyword_text,
                'status' => $keyword->status,
                'bid' => (string) $keyword->bid,
                'external_updated_at' => $this->resolveLocalExternalUpdatedAtIso($keyword),
            ];
        }

        $dssLineItems = DssLineItem::query()
            ->where('ad_account_id', $adAccountId)
            ->where('status', '!=', 'ended')
            ->orderBy('id')
            ->get();

        foreach ($dssLineItems as $lineItem) {
            $snapshot[] = [
                'entity_type' => 'dss_line_item',
                'entity_id' => (int) $lineItem->id,
                'external_id' => $lineItem->external_id,
                'name' => $lineItem->name,
                'status' => $lineItem->status,
                'cpm_bid' => (string) $lineItem->cpm_bid,
                'budget' => (string) $lineItem->budget,
                'external_updated_at' => $this->resolveLocalExternalUpdatedAtIso($lineItem),
            ];
        }

        return $snapshot;
    }

    private function normalizeEntityType(string $rawType): string
    {
        return match (strtolower(trim($rawType))) {
            'campaign', 'campaigns', 'ad_campaign', 'ad_campaigns' => 'campaign',
            'ad_group', 'ad_groups' => 'ad_group',
            'keyword', 'keywords', 'ad_keyword', 'ad_keywords' => 'keyword',
            'dss_line_item', 'dss_line_items' => 'dss_line_item',
            default => strtolower(trim($rawType)),
        };
    }

    private function resolveTargetModel(
        int $adAccountId,
        string $entityType,
        ?int $entityId,
        ?string $externalId,
    ): ?Model {
        $modelClass = match ($entityType) {
            'campaign' => AdCampaign::class,
            'ad_group' => AdGroup::class,
            'keyword' => AdKeyword::class,
            'dss_line_item' => DssLineItem::class,
            default => null,
        };

        if ($modelClass === null) {
            return null;
        }

        if ($entityId !== null && $entityId > 0) {
            $byId = $modelClass::query()
                ->where('ad_account_id', $adAccountId)
                ->find($entityId);

            if ($byId instanceof Model) {
                return $byId;
            }
        }

        if ($externalId !== null && $externalId !== '') {
            return $modelClass::query()
                ->where('ad_account_id', $adAccountId)
                ->where('external_id', $externalId)
                ->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $rawChanges
     * @return array<string, array{local_value: mixed, external_value: mixed}>
     */
    private function computeFieldDiffs(Model $model, string $entityType, array $rawChanges): array
    {
        $allowedFields = self::WRITABLE_FIELDS[$entityType] ?? [];
        $diffs = [];

        foreach ($rawChanges as $field => $rawValue) {
            $fieldName = (string) $field;
            if (! in_array($fieldName, $allowedFields, true)) {
                continue;
            }

            if (in_array($fieldName, self::SCALE_2_FIELDS, true)) {
                $normalizedExt = $this->normalizeScaleField($rawValue, 2, $fieldName === 'total_budget');
                if ($normalizedExt === false) {
                    continue;
                }
                $localRaw = $model->getAttribute($fieldName);
                $normalizedLocal = ($localRaw === null || $localRaw === '')
                    ? null
                    : $this->tryNormalizeDecimal($localRaw, 2);

                if ($this->decimalsDiffer($normalizedLocal, $normalizedExt, 2)) {
                    $diffs[$fieldName] = [
                        'local_value' => $normalizedLocal,
                        'external_value' => $normalizedExt,
                    ];
                }

                continue;
            }

            if (in_array($fieldName, self::SCALE_4_FIELDS, true)) {
                $normalizedExt = $this->normalizeScaleField($rawValue, 4, false);
                if ($normalizedExt === false) {
                    continue;
                }
                $localRaw = $model->getAttribute($fieldName);
                $normalizedLocal = ($localRaw === null || $localRaw === '')
                    ? null
                    : $this->tryNormalizeDecimal($localRaw, 4);

                if ($this->decimalsDiffer($normalizedLocal, $normalizedExt, 4)) {
                    $diffs[$fieldName] = [
                        'local_value' => $normalizedLocal,
                        'external_value' => $normalizedExt,
                    ];
                }

                continue;
            }

            if (! is_string($rawValue) && ! is_int($rawValue) && ! is_float($rawValue)) {
                continue;
            }

            $trimmedExt = trim((string) $rawValue);
            if ($trimmedExt === '') {
                continue;
            }

            if ($fieldName === 'status') {
                $trimmedExt = strtolower($trimmedExt);
                $localStr = strtolower(trim((string) ($model->getAttribute($fieldName) ?? '')));
            } else {
                $localStr = trim((string) ($model->getAttribute($fieldName) ?? ''));
            }

            if ($localStr !== $trimmedExt) {
                $diffs[$fieldName] = [
                    'local_value' => $localStr,
                    'external_value' => $trimmedExt,
                ];
            }
        }

        return $diffs;
    }

    private function normalizeScaleField(mixed $rawValue, int $scale, bool $nullable): string|false|null
    {
        if ($nullable && ($rawValue === null || $rawValue === '')) {
            return null;
        }

        if (! is_int($rawValue) && ! is_float($rawValue) && ! is_string($rawValue)) {
            return false;
        }

        $normalized = $this->tryNormalizeDecimal($rawValue, $scale);

        return $normalized ?? false;
    }

    private function tryNormalizeDecimal(mixed $value, int $scale): ?string
    {
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }

        try {
            return $this->metricsCalculator->normalizeDecimal($value, $scale);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function decimalsDiffer(?string $localValue, ?string $externalValue, int $scale): bool
    {
        if ($localValue === null && $externalValue === null) {
            return false;
        }

        if ($localValue === null || $externalValue === null) {
            return true;
        }

        return bccomp($localValue, $externalValue, $scale) !== 0;
    }

    private function resolveLocalExternalUpdatedAt(Model $model): ?Carbon
    {
        $extra = is_array($model->getAttribute('extra_attributes'))
            ? $model->getAttribute('extra_attributes')
            : [];

        $raw = $model->getAttribute('external_updated_at') ?? ($extra['external_updated_at'] ?? null);

        return $this->parseUtcCarbon($raw);
    }

    private function resolveLocalExternalUpdatedAtIso(Model $model): ?string
    {
        $dt = $this->resolveLocalExternalUpdatedAt($model);

        return $dt !== null ? $this->formatCarbonIso($dt) : null;
    }

    private function parseUtcCarbon(mixed $raw): ?Carbon
    {
        if ($raw instanceof DateTimeInterface) {
            return Carbon::instance($raw)->utc();
        }

        if (is_string($raw) && trim($raw) !== '') {
            try {
                return Carbon::parse(trim($raw), 'UTC')->utc();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function formatCarbonIso(Carbon $dt): string
    {
        return $dt->copy()->utc()->toIso8601ZuluString() ?? $dt->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function resolveEntityName(Model $model): string
    {
        return (string) ($model->getAttribute('name')
            ?? $model->getAttribute('keyword_text')
            ?? $model->getAttribute('external_id')
            ?? "#{$model->getKey()}");
    }
}
