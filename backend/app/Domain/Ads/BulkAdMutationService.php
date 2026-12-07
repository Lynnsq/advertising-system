<?php

declare(strict_types=1);

namespace App\Domain\Ads;

use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\EventAnnotationRecorder;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\ProcessBulkAdMutationJob;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AsyncTask;
use App\Models\DssLineItem;
use App\Models\User;
use App\Support\MetricsCalculator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class BulkAdMutationService
{
    public const int SYNC_THRESHOLD = 100;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly WalmartRuleValidator $ruleValidator,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     * @return array{http_status: int, data: array<string, mixed>}
     */
    public function handle(
        User $user,
        string $entityType,
        array $payload,
        string $idempotencyKey,
        array $options = [],
    ): array {
        $normalizedType = $this->normalizeEntityType($entityType);
        $action = strtolower(trim((string) ($payload['action'] ?? '')));
        $valueType = isset($payload['value_type']) && is_string($payload['value_type'])
            ? strtolower(trim($payload['value_type']))
            : null;
        $value = $payload['value'] ?? null;
        $forceAsync = (bool) ($payload['force_async'] ?? false);

        $this->assertValidActionForEntityType($normalizedType, $action, $value);

        $uniqueIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, (array) ($payload['ids'] ?? [])),
            static fn (int $id): bool => $id > 0,
        )));

        if ($uniqueIds === []) {
            throw ValidationException::withMessages(['ids' => ['At least one valid target ID is required.']]);
        }

        $modelClass = $this->resolveModelClass($normalizedType);
        $tenantId = (int) $this->tenantContext->tenantId();

        /** @var EloquentCollection<int, Model> $entities */
        $entities = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): EloquentCollection => $modelClass::query()
                ->whereIn('id', $uniqueIds)
                ->get()
                ->keyBy('id'),
        );

        foreach ($uniqueIds as $id) {
            $entity = $entities->get($id);
            if (! $entity instanceof Model) {
                throw (new ModelNotFoundException)->setModel($modelClass, [$id]);
            }

            if (! $this->allowsEntity($user, $normalizedType, $entity)) {
                throw new AccessDeniedHttpException('Insufficient data scope for one or more selected entities.');
            }
        }

        if (count($uniqueIds) > self::SYNC_THRESHOLD || $forceAsync) {
            $existingTask = AsyncTask::query()
                ->with('user')
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingTask instanceof AsyncTask) {
                return [
                    'http_status' => 202,
                    'data' => [
                        'mode' => 'async',
                        'total' => (int) $existingTask->total_rows,
                        'succeeded' => (int) ($existingTask->result_summary['succeeded'] ?? 0),
                        'failed' => (int) ($existingTask->result_summary['failed'] ?? 0),
                        'task_id' => (int) $existingTask->id,
                        'task' => $this->serializeAsyncTask($existingTask),
                    ],
                ];
            }

            /** @var AsyncTask $task */
            $task = AsyncTask::query()->create([
                'tenant_id' => $tenantId,
                'user_id' => (int) $user->id,
                'task_type' => "bulk_{$normalizedType}",
                'format' => null,
                'idempotency_key' => $idempotencyKey,
                'status' => 'pending',
                'progress' => 0,
                'total_rows' => count($uniqueIds),
                'processed_rows' => 0,
                'payload' => [
                    'entity_type' => $normalizedType,
                    'ids' => $uniqueIds,
                    'action' => $action,
                    'value_type' => $valueType,
                    'value' => $value,
                    'idempotency_key' => $idempotencyKey,
                    'fault' => $options['fault'] ?? null,
                ],
            ]);

            ProcessBulkAdMutationJob::dispatch((int) $task->id)->onQueue('bulk_ops');

            $task->load('user');

            $this->auditLogger->log(
                module: 'ads',
                action: "queue_bulk_{$action}_{$normalizedType}",
                auditableType: AsyncTask::class,
                auditableId: $task->id,
                after: [
                    'task_id' => $task->id,
                    'entity_type' => $normalizedType,
                    'action' => $action,
                    'total' => count($uniqueIds),
                ],
                actorType: 'human',
                executionStatus: 'success',
                tenantId: $tenantId,
                actor: $user,
            );

            return [
                'http_status' => 202,
                'data' => [
                    'mode' => 'async',
                    'total' => count($uniqueIds),
                    'succeeded' => 0,
                    'failed' => 0,
                    'task_id' => (int) $task->id,
                    'task' => $this->serializeAsyncTask($task),
                ],
            ];
        }

        $orderedEntities = [];
        foreach ($uniqueIds as $id) {
            $orderedEntities[] = $entities->get($id);
        }

        $result = $this->processEntitiesChunk(
            user: $user,
            entityType: $normalizedType,
            entities: array_values(array_filter($orderedEntities, static fn (mixed $m): bool => $m instanceof Model)),
            action: $action,
            valueType: $valueType,
            value: $value,
            idempotencyKey: $idempotencyKey,
            options: $options,
        );

        $this->auditLogger->log(
            module: 'ads',
            action: "batch_{$action}_{$normalizedType}",
            auditableType: $modelClass,
            auditableId: null,
            after: [
                'action' => $action,
                'value_type' => $valueType,
                'value' => $value,
                'total' => $result['total'],
                'succeeded' => $result['succeeded'],
                'failed' => $result['failed'],
                'ids' => $uniqueIds,
            ],
            actorType: 'human',
            executionStatus: $result['failed'] > 0 && $result['succeeded'] === 0 ? 'failed' : 'success',
            errorMessage: $result['errors'][0]['message'] ?? null,
            tenantId: $tenantId,
            actor: $user,
        );

        return [
            'http_status' => 200,
            'data' => [
                'mode' => 'sync',
                ...$result,
            ],
        ];
    }

    public function executeAsyncTask(AsyncTask $task, User $user): void
    {
        $payload = is_array($task->payload) ? $task->payload : [];
        $entityType = $this->normalizeEntityType((string) ($payload['entity_type'] ?? 'campaigns'));
        $action = strtolower(trim((string) ($payload['action'] ?? '')));
        $valueType = isset($payload['value_type']) && is_string($payload['value_type'])
            ? strtolower(trim($payload['value_type']))
            : null;
        $value = $payload['value'] ?? null;
        $idempotencyKey = (string) ($payload['idempotency_key'] ?? $task->idempotency_key ?? Str::uuid());
        $options = isset($payload['fault']) && is_string($payload['fault']) && $payload['fault'] !== ''
            ? ['fault' => $payload['fault']]
            : [];

        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, (array) ($payload['ids'] ?? [])),
            static fn (int $id): bool => $id > 0,
        )));

        $modelClass = $this->resolveModelClass($entityType);
        $total = count($ids);
        $processed = 0;
        $succeeded = 0;
        $failed = 0;
        $errors = [];

        foreach (array_chunk($ids, 50) as $chunkIndex => $chunkIds) {
            /** @var EloquentCollection<int, Model> $chunkModels */
            $chunkModels = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): EloquentCollection => $modelClass::query()
                    ->whereIn('id', $chunkIds)
                    ->get()
                    ->keyBy('id'),
            );

            $scopedModels = [];
            foreach ($chunkIds as $id) {
                $entity = $chunkModels->get($id);
                if (! $entity instanceof Model) {
                    $processed++;
                    $failed++;
                    $errors[] = ['id' => $id, 'message' => 'Entity not found in tenant.'];

                    continue;
                }

                if (! $this->allowsEntity($user, $entityType, $entity)) {
                    $processed++;
                    $failed++;
                    $errors[] = ['id' => $id, 'message' => 'Insufficient data scope.'];

                    continue;
                }

                $scopedModels[] = $entity;
            }

            if ($scopedModels !== []) {
                $chunkResult = $this->processEntitiesChunk(
                    user: $user,
                    entityType: $entityType,
                    entities: $scopedModels,
                    action: $action,
                    valueType: $valueType,
                    value: $value,
                    idempotencyKey: "{$idempotencyKey}:chunk:{$chunkIndex}",
                    options: $options,
                );

                $processed += $chunkResult['total'];
                $succeeded += $chunkResult['succeeded'];
                $failed += $chunkResult['failed'];
                foreach ($chunkResult['errors'] as $err) {
                    if (count($errors) < 100) {
                        $errors[] = $err;
                    }
                }
            }

            $progress = $total > 0 ? min(95, 5 + intdiv($processed * 90, $total)) : 95;
            $task->forceFill([
                'processed_rows' => $processed,
                'progress' => $progress,
            ])->save();
        }

        $finalStatus = match (true) {
            $failed === 0 => 'completed',
            $succeeded > 0 => 'partial_failed',
            default => 'failed',
        };

        $task->forceFill([
            'status' => $finalStatus,
            'progress' => 100,
            'total_rows' => $total,
            'processed_rows' => $processed,
            'result_summary' => [
                'total' => $total,
                'succeeded' => $succeeded,
                'failed' => $failed,
                'errors' => array_slice($errors, 0, 50),
            ],
            'error_message' => $finalStatus === 'failed' ? ($errors[0]['message'] ?? 'Bulk mutation failed.') : null,
            'finished_at' => Carbon::now('UTC'),
        ])->save();

        $this->auditLogger->log(
            module: 'ads',
            action: "async_bulk_{$action}_{$entityType}",
            auditableType: AsyncTask::class,
            auditableId: $task->id,
            after: [
                'total' => $total,
                'succeeded' => $succeeded,
                'failed' => $failed,
                'status' => $finalStatus,
            ],
            actorType: 'human',
            executionStatus: $finalStatus === 'failed' ? 'failed' : 'success',
            errorMessage: $finalStatus === 'failed' ? ($errors[0]['message'] ?? 'Bulk mutation failed.') : null,
            tenantId: (int) $task->tenant_id,
            actor: $user,
        );
    }

    /**
     * @param  list<Model>  $entities
     * @param  array<string, mixed>  $options
     * @return array{
     *     total: int,
     *     succeeded: int,
     *     failed: int,
     *     items: list<array<string, mixed>>,
     *     errors: list<array{id: int, message: string}>,
     * }
     */
    private function processEntitiesChunk(
        User $user,
        string $entityType,
        array $entities,
        string $action,
        ?string $valueType,
        mixed $value,
        string $idempotencyKey,
        array $options,
    ): array {
        $itemsById = [];
        $errors = [];
        $succeeded = 0;
        $failed = 0;

        /** @var array<int, list<array{entity: Model, updates: array<string, mixed>, deleted: bool}>> $pendingByAccount */
        $pendingByAccount = [];

        $campaignIdsToLoad = [];
        $adGroupIdsToLoad = [];
        foreach ($entities as $entity) {
            if ($entityType !== 'campaigns') {
                $campaignIdsToLoad[] = (int) $entity->getAttribute('campaign_id');
            }
            if ($entityType === 'items') {
                $adGroupIdsToLoad[] = (int) $entity->getAttribute('ad_group_id');
            }
        }

        $campaignsMap = $campaignIdsToLoad === []
            ? []
            : $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdCampaign::query()
                    ->whereIn('id', array_values(array_unique($campaignIdsToLoad)))
                    ->get()
                    ->keyBy('id')
                    ->all(),
            );

        $adGroupsMap = $adGroupIdsToLoad === []
            ? []
            : $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdGroup::query()
                    ->whereIn('id', array_values(array_unique($adGroupIdsToLoad)))
                    ->get()
                    ->keyBy('id')
                    ->all(),
            );

        foreach ($entities as $entity) {
            $id = (int) $entity->getKey();
            $accountId = (int) $entity->getAttribute('ad_account_id');
            $tenantId = (int) $entity->getAttribute('tenant_id');

            try {
                if ($action === 'delete') {
                    $entity->delete();
                    $pendingByAccount[$accountId][] = [
                        'entity' => $entity,
                        'updates' => ['status' => 'deleted'],
                        'deleted' => true,
                    ];

                    continue;
                }

                $updates = $this->computeUpdatesForEntity(
                    entityType: $entityType,
                    entity: $entity,
                    action: $action,
                    valueType: $valueType,
                    value: $value,
                    tenantId: $tenantId,
                    campaignsMap: $campaignsMap,
                    adGroupsMap: $adGroupsMap,
                );

                $entity->forceFill([
                    ...$updates,
                    'sync_state' => 'pending',
                    'sync_error' => null,
                ])->save();

                $pendingByAccount[$accountId][] = [
                    'entity' => $entity,
                    'updates' => $updates,
                    'deleted' => false,
                ];
            } catch (ValidationException $e) {
                $failed++;
                $message = collect($e->errors())->flatten()->first() ?? $e->getMessage();
                $itemsById[$id] = [
                    'id' => $id,
                    'status' => 'failed',
                    'sync_state' => (string) ($entity->getAttribute('sync_state') ?? 'failed'),
                    'error' => (string) $message,
                ];
                $errors[] = ['id' => $id, 'message' => (string) $message];
            }
        }

        foreach ($pendingByAccount as $accountId => $entries) {
            $operations = array_map(
                static fn (array $entry): array => [
                    'id' => (int) $entry['entity']->getKey(),
                    'external_id' => $entry['entity']->getAttribute('external_id'),
                    'changes' => $entry['updates'],
                ],
                $entries,
            );

            try {
                $syncResult = $this->adapter->batchSync(
                    entityType: $entityType,
                    adAccountId: (int) $accountId,
                    operations: $operations,
                    idempotencyKey: "{$idempotencyKey}:acc:{$accountId}",
                    options: $options,
                );

                $now = Carbon::now('UTC');
                foreach ($entries as $entry) {
                    $entity = $entry['entity'];
                    $id = (int) $entity->getKey();

                    if (! $entry['deleted']) {
                        $syncPatch = [
                            'sync_state' => 'synced',
                            'sync_error' => null,
                        ];
                        if (in_array('last_synced_at', $entity->getFillable(), true)) {
                            $syncPatch['last_synced_at'] = $now;
                        }
                        if (in_array('external_updated_at', $entity->getFillable(), true)) {
                            $syncPatch['external_updated_at'] = $now;
                        }
                        $entity->forceFill($syncPatch)->save();
                    }

                    $succeeded++;
                    $itemsById[$id] = [
                        'id' => $id,
                        'status' => 'success',
                        'sync_state' => 'synced',
                        'error' => null,
                    ];

                    if (! $syncResult->replayed && ! $entry['deleted']) {
                        $eventType = match (true) {
                            str_contains($action, 'budget') => 'budget_change',
                            str_contains($action, 'bid') => 'manual_bid_change',
                            default => 'manual_status_change',
                        };
                        $this->annotationRecorder->record(
                            accountId: (int) $accountId,
                            entityType: rtrim($entityType, 's'),
                            entityId: $id,
                            eventType: $eventType,
                            title: sprintf('Batch %s on %s #%d', $action, rtrim($entityType, 's'), $id),
                            detail: ['action' => $action, 'updates' => $entry['updates']],
                            actorName: $user->name,
                            tenantId: (int) $entity->getAttribute('tenant_id'),
                        );
                    }
                }
            } catch (PlatformRateLimitException|PlatformSyncException $e) {
                $errorMsg = Str::limit($e->getMessage(), 490);
                foreach ($entries as $entry) {
                    $entity = $entry['entity'];
                    $id = (int) $entity->getKey();
                    if (! $entry['deleted']) {
                        $entity->forceFill([
                            'sync_state' => 'failed',
                            'sync_error' => $errorMsg,
                        ])->save();
                    }

                    $failed++;
                    $itemsById[$id] = [
                        'id' => $id,
                        'status' => 'failed',
                        'sync_state' => 'failed',
                        'error' => $e->getMessage(),
                    ];
                    $errors[] = ['id' => $id, 'message' => $e->getMessage()];
                }
            }
        }

        $orderedItems = [];
        foreach ($entities as $entity) {
            $id = (int) $entity->getKey();
            if (isset($itemsById[$id])) {
                $orderedItems[] = $itemsById[$id];
            }
        }

        return [
            'total' => count($entities),
            'succeeded' => $succeeded,
            'failed' => $failed,
            'items' => $orderedItems,
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<int|string, AdCampaign>  $campaignsMap
     * @param  array<int|string, AdGroup>  $adGroupsMap
     * @return array<string, mixed>
     */
    private function computeUpdatesForEntity(
        string $entityType,
        Model $entity,
        string $action,
        ?string $valueType,
        mixed $value,
        int $tenantId,
        array $campaignsMap,
        array $adGroupsMap,
    ): array {
        if ($action === 'enable') {
            return ['status' => 'enabled'];
        }

        if ($action === 'pause') {
            return ['status' => 'paused'];
        }

        if ($value === null || $value === '') {
            throw ValidationException::withMessages(['value' => ['Value is required for bid/budget batch actions.']]);
        }

        if ($entityType === 'campaigns') {
            /** @var AdCampaign $entity */
            $currentDaily = $this->metricsCalculator->normalizeDecimal((string) $entity->daily_budget, 2);
            $newDaily = $this->applyNumericAdjustment($currentDaily, $action, $valueType, $value, 2);

            $errors = $this->ruleValidator->validateCampaignBudgets(
                campaignType: $entity->campaign_type,
                dailyBudget: $newDaily,
                totalBudget: $entity->total_budget !== null ? (string) $entity->total_budget : null,
                tenantId: $tenantId,
            );

            if ($errors !== []) {
                throw ValidationException::withMessages(['value' => $errors]);
            }

            return ['daily_budget' => $newDaily];
        }

        $campaignId = (int) $entity->getAttribute('campaign_id');
        $campaign = $campaignsMap[$campaignId] ?? null;
        if (! $campaign instanceof AdCampaign) {
            throw ValidationException::withMessages(['campaign_id' => ['Parent campaign not found.']]);
        }

        if ($entityType === 'ad_groups') {
            /** @var AdGroup $entity */
            $currentBid = $this->metricsCalculator->normalizeDecimal((string) $entity->default_bid, 4);
            $newBid = $this->applyNumericAdjustment($currentBid, $action, $valueType, $value, 4);

            $errors = $this->ruleValidator->validateBid(
                campaignType: $campaign->campaign_type,
                targetingType: $campaign->targeting_type,
                bid: $newBid,
                tenantId: $tenantId,
            );

            if ($errors !== []) {
                throw ValidationException::withMessages(['value' => $errors]);
            }

            return ['default_bid' => $newBid];
        }

        if ($entityType === 'items') {
            /** @var AdItem $entity */
            $baseBidRaw = $entity->bid;
            if ($baseBidRaw === null) {
                $adGroup = $adGroupsMap[(int) $entity->ad_group_id] ?? null;
                $baseBidRaw = $adGroup instanceof AdGroup ? $adGroup->default_bid : '0.0000';
            }

            $currentBid = $this->metricsCalculator->normalizeDecimal((string) $baseBidRaw, 4);
            $newBid = $this->applyNumericAdjustment($currentBid, $action, $valueType, $value, 4);

            $errors = $this->ruleValidator->validateBid(
                campaignType: $campaign->campaign_type,
                targetingType: $campaign->targeting_type,
                bid: $newBid,
                tenantId: $tenantId,
            );

            if ($errors !== []) {
                throw ValidationException::withMessages(['value' => $errors]);
            }

            return ['bid' => $newBid];
        }

        if ($entityType === 'dss_line_items') {
            /** @var DssLineItem $entity */
            if (str_contains($action, 'cpm_bid')) {
                $currentCpmBid = $this->metricsCalculator->normalizeDecimal((string) $entity->cpm_bid, 4);
                $newCpmBid = $this->applyNumericAdjustment($currentCpmBid, $action, $valueType, $value, 4);

                $errors = $this->ruleValidator->validateDssLineItem(
                    cpmBid: $newCpmBid,
                    budget: $this->metricsCalculator->normalizeDecimal((string) $entity->budget, 2),
                    tenantId: $tenantId,
                );

                if ($errors !== []) {
                    throw ValidationException::withMessages(['value' => $errors]);
                }

                return ['cpm_bid' => $newCpmBid];
            }

            $currentBudget = $this->metricsCalculator->normalizeDecimal((string) $entity->budget, 2);
            $newBudget = $this->applyNumericAdjustment($currentBudget, $action, $valueType, $value, 2);

            $errors = $this->ruleValidator->validateDssLineItem(
                cpmBid: $this->metricsCalculator->normalizeDecimal((string) $entity->cpm_bid, 4),
                budget: $newBudget,
                tenantId: $tenantId,
            );

            if ($errors !== []) {
                throw ValidationException::withMessages(['value' => $errors]);
            }

            return ['budget' => $newBudget];
        }

        /** @var AdKeyword $entity */
        $currentBid = $this->metricsCalculator->normalizeDecimal((string) $entity->bid, 4);
        $newBid = $this->applyNumericAdjustment($currentBid, $action, $valueType, $value, 4);

        $errors = $this->ruleValidator->validateBid(
            campaignType: $campaign->campaign_type,
            targetingType: $campaign->targeting_type,
            bid: $newBid,
            tenantId: $tenantId,
        );

        if ($errors !== []) {
            throw ValidationException::withMessages(['value' => $errors]);
        }

        return ['bid' => $newBid];
    }

    private function applyNumericAdjustment(
        string $current,
        string $action,
        ?string $valueType,
        mixed $value,
        int $scale,
    ): string {
        $rawValue = is_numeric($value) ? $value : (string) $value;

        try {
            $normalizedInput = $this->metricsCalculator->normalizeDecimal($rawValue, $scale + 2);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['value' => ['Value must be a valid decimal number.']]);
        }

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
                    $scale + 6,
                ),
                $scale,
            ),
            'delta_fixed' => $this->metricsCalculator->roundHalfUp(
                bcadd($current, $normalizedInput, $scale + 2),
                $scale,
            ),
            default => $this->metricsCalculator->roundHalfUp($normalizedInput, $scale),
        };
    }

    private function normalizeEntityType(string $entityType): string
    {
        return match (strtolower(trim($entityType))) {
            'campaign', 'campaigns' => 'campaigns',
            'ad_group', 'ad_groups' => 'ad_groups',
            'item', 'items', 'ad_item', 'ad_items' => 'items',
            'keyword', 'keywords', 'ad_keyword', 'ad_keywords' => 'keywords',
            'negative_keyword', 'negative_keywords', 'ad_negative_keyword', 'ad_negative_keywords' => 'negative_keywords',
            'dss_line_item', 'dss_line_items' => 'dss_line_items',
            default => throw new InvalidArgumentException("Unsupported bulk entity type: {$entityType}"),
        };
    }

    /**
     * @return class-string<Model>
     */
    private function resolveModelClass(string $normalizedType): string
    {
        return match ($normalizedType) {
            'campaigns' => AdCampaign::class,
            'ad_groups' => AdGroup::class,
            'items' => AdItem::class,
            'keywords' => AdKeyword::class,
            'negative_keywords' => AdNegativeKeyword::class,
            'dss_line_items' => DssLineItem::class,
        };
    }

    private function allowsEntity(User $user, string $normalizedType, Model $entity): bool
    {
        return match ($normalizedType) {
            'campaigns' => $entity instanceof AdCampaign && $this->scopeGuard->allowsCampaign($user, $entity),
            'ad_groups' => $entity instanceof AdGroup && $this->scopeGuard->allowsAdGroup($user, $entity),
            'items' => $entity instanceof AdItem && $this->scopeGuard->allowsAdItem($user, $entity),
            'keywords' => $entity instanceof AdKeyword && $this->scopeGuard->allowsAdKeyword($user, $entity),
            'negative_keywords' => $entity instanceof AdNegativeKeyword && $this->scopeGuard->allowsAdNegativeKeyword($user, $entity),
            'dss_line_items' => $entity instanceof DssLineItem && $this->scopeGuard->allowsDssLineItem($user, $entity),
        };
    }

    private function assertValidActionForEntityType(string $normalizedType, string $action, mixed $value): void
    {
        $allowedActions = match ($normalizedType) {
            'campaigns' => ['enable', 'pause', 'delete', 'set_daily_budget', 'adjust_daily_budget_pct', 'adjust_daily_budget_fixed'],
            'ad_groups' => ['enable', 'pause', 'delete', 'set_default_bid', 'adjust_default_bid_pct', 'adjust_default_bid_fixed', 'set_bid', 'adjust_bid_pct', 'adjust_bid_fixed'],
            'items', 'keywords' => ['enable', 'pause', 'delete', 'set_bid', 'adjust_bid_pct', 'adjust_bid_fixed'],
            'negative_keywords' => ['enable', 'pause', 'delete'],
            'dss_line_items' => ['enable', 'pause', 'delete', 'set_cpm_bid', 'adjust_cpm_bid_pct', 'adjust_cpm_bid_fixed', 'set_budget', 'adjust_budget_pct', 'adjust_budget_fixed'],
        };

        if (! in_array($action, $allowedActions, true)) {
            throw ValidationException::withMessages([
                'action' => ["Action '{$action}' is not supported for {$normalizedType}."],
            ]);
        }

        if (! in_array($action, ['enable', 'pause', 'delete'], true) && ($value === null || $value === '')) {
            throw ValidationException::withMessages([
                'value' => ['Value is required for this batch action.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAsyncTask(AsyncTask $task): array
    {
        return [
            'id' => (int) $task->id,
            'tenant_id' => (int) $task->tenant_id,
            'user_id' => (int) $task->user_id,
            'user_name' => $task->relationLoaded('user') ? $task->user?->name : null,
            'task_type' => $task->task_type,
            'format' => $task->format,
            'status' => $task->status,
            'progress' => (int) $task->progress,
            'total_rows' => (int) $task->total_rows,
            'processed_rows' => (int) $task->processed_rows,
            'file_name' => $task->file_name,
            'file_size' => $task->file_size !== null ? (int) $task->file_size : null,
            'result_summary' => $task->result_summary,
            'error_message' => $task->error_message,
            'created_at' => $task->created_at?->utc()->toIso8601ZuluString(),
            'started_at' => $task->started_at?->utc()->toIso8601ZuluString(),
            'finished_at' => $task->finished_at?->utc()->toIso8601ZuluString(),
            'expires_at' => $task->expires_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
