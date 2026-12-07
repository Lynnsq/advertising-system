<?php

declare(strict_types=1);

namespace App\Domain\Ads;

use App\Domain\AdPlatform\Contracts\AdapterSyncResult;
use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\EventAnnotationRecorder;
use App\Domain\Tenancy\DataScopeResolver;
use App\Models\AdCampaign;
use App\Support\MetricsCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdEntityMutationService
{
    public function __construct(
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly WalmartRuleValidator $ruleValidator,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
        private readonly DataScopeResolver $dataScopeResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $attributesToSave
     * @param  array<string, mixed>  $options
     * @return array{
     *     entity: Model,
     *     rate_limited: bool,
     *     sync_failed: bool,
     *     error_message: ?string,
     *     sync_result: ?AdapterSyncResult,
     * }
     */
    public function inlineUpdate(
        Model $entity,
        int $adAccountId,
        string $entityType,
        array $attributesToSave,
        string $idempotencyKey,
        array $options = [],
    ): array {
        $normalizedAttributes = $this->validateAndNormalizeAttributes($entity, $entityType, $attributesToSave);

        $before = $entity->toArray();

        $pendingAttributes = [
            ...$normalizedAttributes,
            'sync_state' => 'pending',
            'sync_error' => null,
        ];

        $existingExtra = $entity->getAttribute('extra_attributes');
        if (is_array($existingExtra) && (($existingExtra['externally_modified'] ?? false) === true)) {
            $mergedExtra = $existingExtra;
            if (isset($normalizedAttributes['extra_attributes']) && is_array($normalizedAttributes['extra_attributes'])) {
                $mergedExtra = [...$mergedExtra, ...$normalizedAttributes['extra_attributes']];
            }
            $mergedExtra['externally_modified'] = false;
            $pendingAttributes['extra_attributes'] = $mergedExtra;
        }

        $entity->forceFill($pendingAttributes)->save();

        return $this->syncPersistedEntity(
            entity: $entity,
            adAccountId: $adAccountId,
            entityType: $entityType,
            before: $before,
            changedAttributes: $normalizedAttributes,
            idempotencyKey: $idempotencyKey,
            options: $options,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{
     *     entity: Model,
     *     rate_limited: bool,
     *     sync_failed: bool,
     *     error_message: ?string,
     *     sync_result: ?AdapterSyncResult,
     * }
     */
    public function syncCreated(
        Model $entity,
        int $adAccountId,
        string $entityType,
        string $idempotencyKey,
        array $options = [],
    ): array {
        return $this->syncPersistedEntity(
            entity: $entity,
            adAccountId: $adAccountId,
            entityType: $entityType,
            before: null,
            changedAttributes: $entity->toArray(),
            idempotencyKey: $idempotencyKey,
            options: [
                ...$options,
                'audit_action' => $options['audit_action'] ?? "create_{$entityType}",
                'skip_annotation' => $options['skip_annotation'] ?? true,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{
     *     entity: Model,
     *     rate_limited: bool,
     *     sync_failed: bool,
     *     error_message: ?string,
     *     sync_result: ?AdapterSyncResult,
     * }
     */
    public function retrySync(
        Model $entity,
        int $adAccountId,
        string $entityType,
        string $idempotencyKey,
        array $options = [],
    ): array {
        $before = $entity->toArray();

        $entity->forceFill([
            'sync_state' => 'pending',
            'sync_error' => null,
        ])->save();

        return $this->syncPersistedEntity(
            entity: $entity,
            adAccountId: $adAccountId,
            entityType: $entityType,
            before: $before,
            changedAttributes: [],
            idempotencyKey: $idempotencyKey,
            options: [
                ...$options,
                'audit_action' => $options['audit_action'] ?? "retry_sync_{$entityType}",
                'force_annotation_type' => 'external_sync',
            ],
        );
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $changedAttributes
     * @param  array<string, mixed>  $options
     * @return array{
     *     entity: Model,
     *     rate_limited: bool,
     *     sync_failed: bool,
     *     error_message: ?string,
     *     sync_result: ?AdapterSyncResult,
     * }
     */
    private function syncPersistedEntity(
        Model $entity,
        int $adAccountId,
        string $entityType,
        ?array $before,
        array $changedAttributes,
        string $idempotencyKey,
        array $options,
    ): array {
        $tenantId = (int) $entity->getAttribute('tenant_id');
        $auditAction = is_string($options['audit_action'] ?? null)
            ? $options['audit_action']
            : "update_{$entityType}";

        $syncPayload = $this->buildAdapterPayload($entity, $entityType, $changedAttributes);

        try {
            $result = $this->adapter->syncEntity(
                entityType: $entityType,
                adAccountId: $adAccountId,
                payload: $syncPayload,
                idempotencyKey: $idempotencyKey,
                options: $options,
            );

            $syncUpdates = [
                'sync_state' => 'synced',
                'sync_error' => null,
            ];

            if (in_array('last_synced_at', $entity->getFillable(), true)) {
                $syncUpdates['last_synced_at'] = Carbon::now('UTC');
            }

            if (in_array('external_updated_at', $entity->getFillable(), true)) {
                $syncUpdates['external_updated_at'] = Carbon::now('UTC');
            }

            $currentExternalId = $entity->getAttribute('external_id');
            if (($currentExternalId === null || $currentExternalId === '') && $result->externalId !== null) {
                $syncUpdates['external_id'] = $result->externalId;
            }

            $entity->forceFill($syncUpdates)->save();
            $fresh = $entity->fresh() ?? $entity;

            $this->auditLogger->log(
                module: 'ads',
                action: $auditAction,
                auditableType: $entity::class,
                auditableId: $entity->getKey(),
                before: $before,
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'success',
                apiLatencyMs: $result->latencyMs,
                tenantId: $tenantId,
            );

            if (! $result->replayed && ($options['skip_annotation'] ?? false) !== true) {
                $this->recordAnnotationIfApplicable(
                    entity: $fresh,
                    adAccountId: $adAccountId,
                    entityType: $entityType,
                    changedAttributes: $changedAttributes,
                    before: $before,
                    tenantId: $tenantId,
                    forcedEventType: is_string($options['force_annotation_type'] ?? null)
                        ? $options['force_annotation_type']
                        : null,
                );
            }

            return [
                'entity' => $fresh,
                'rate_limited' => false,
                'sync_failed' => false,
                'error_message' => null,
                'sync_result' => $result,
            ];
        } catch (PlatformRateLimitException $e) {
            $entity->forceFill([
                'sync_state' => 'failed',
                'sync_error' => Str::limit($e->getMessage(), 490),
            ])->save();

            $fresh = $entity->fresh() ?? $entity;

            $this->auditLogger->log(
                module: 'ads',
                action: $auditAction,
                auditableType: $entity::class,
                auditableId: $entity->getKey(),
                before: $before,
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: $tenantId,
            );

            return [
                'entity' => $fresh,
                'rate_limited' => true,
                'sync_failed' => true,
                'error_message' => $e->getMessage(),
                'sync_result' => null,
            ];
        } catch (PlatformSyncException $e) {
            $entity->forceFill([
                'sync_state' => 'failed',
                'sync_error' => Str::limit($e->getMessage(), 490),
            ])->save();

            $fresh = $entity->fresh() ?? $entity;

            $this->auditLogger->log(
                module: 'ads',
                action: $auditAction,
                auditableType: $entity::class,
                auditableId: $entity->getKey(),
                before: $before,
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: $tenantId,
            );

            return [
                'entity' => $fresh,
                'rate_limited' => false,
                'sync_failed' => true,
                'error_message' => $e->getMessage(),
                'sync_result' => null,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $attributesToSave
     * @return array<string, mixed>
     */
    private function validateAndNormalizeAttributes(
        Model $entity,
        string $entityType,
        array $attributesToSave,
    ): array {
        if ($attributesToSave === []) {
            return [];
        }

        $tenantId = (int) $entity->getAttribute('tenant_id');
        $normalized = $attributesToSave;

        if ($entityType === 'campaign') {
            $campaignType = (string) ($normalized['campaign_type'] ?? $entity->getAttribute('campaign_type'));

            if (array_key_exists('daily_budget', $normalized) || array_key_exists('total_budget', $normalized)) {
                $dailyRaw = $normalized['daily_budget'] ?? $entity->getAttribute('daily_budget');
                $totalRaw = array_key_exists('total_budget', $normalized)
                    ? $normalized['total_budget']
                    : $entity->getAttribute('total_budget');

                $budgetErrors = $this->ruleValidator->validateCampaignBudgets(
                    campaignType: $campaignType,
                    dailyBudget: is_numeric($dailyRaw) ? $dailyRaw : (string) $dailyRaw,
                    totalBudget: $totalRaw === null || $totalRaw === '' ? null : (is_numeric($totalRaw) ? $totalRaw : (string) $totalRaw),
                    tenantId: $tenantId,
                );

                if ($budgetErrors !== []) {
                    $errorField = array_key_exists('daily_budget', $normalized) ? 'daily_budget' : 'total_budget';
                    throw ValidationException::withMessages([$errorField => $budgetErrors]);
                }

                if (array_key_exists('daily_budget', $normalized)) {
                    $normalized['daily_budget'] = $this->metricsCalculator->normalizeDecimal($normalized['daily_budget'], 2);
                }
                if (array_key_exists('total_budget', $normalized)) {
                    $normalized['total_budget'] = ($normalized['total_budget'] === null || $normalized['total_budget'] === '')
                        ? null
                        : $this->metricsCalculator->normalizeDecimal($normalized['total_budget'], 2);
                }
            }

            if (isset($normalized['extra_attributes']) && is_array($normalized['extra_attributes'])) {
                $placements = is_array($normalized['extra_attributes']['placement_multipliers'] ?? null)
                    ? $normalized['extra_attributes']['placement_multipliers']
                    : [];
                $platforms = is_array($normalized['extra_attributes']['platform_multipliers'] ?? null)
                    ? $normalized['extra_attributes']['platform_multipliers']
                    : [];

                if ($placements !== [] || $platforms !== []) {
                    $multiplierErrors = $this->ruleValidator->validateMultipliers(
                        $placements,
                        $platforms,
                        $tenantId,
                    );

                    if ($multiplierErrors !== []) {
                        throw ValidationException::withMessages(['multipliers' => $multiplierErrors]);
                    }
                }
            }
        } elseif ($entityType === 'ad_group' && array_key_exists('default_bid', $normalized)) {
            $campaign = $this->loadCampaignForEntity($entity);
            $bidErrors = $this->ruleValidator->validateBid(
                campaignType: $campaign->campaign_type,
                targetingType: $campaign->targeting_type,
                bid: $normalized['default_bid'],
                tenantId: $tenantId,
            );

            if ($bidErrors !== []) {
                throw ValidationException::withMessages(['default_bid' => $bidErrors]);
            }

            $normalized['default_bid'] = $this->metricsCalculator->normalizeDecimal($normalized['default_bid'], 4);
        } elseif ($entityType === 'item' && array_key_exists('bid', $normalized)) {
            if ($normalized['bid'] === null || $normalized['bid'] === '') {
                $normalized['bid'] = null;
            } else {
                $campaign = $this->loadCampaignForEntity($entity);
                $bidErrors = $this->ruleValidator->validateBid(
                    campaignType: $campaign->campaign_type,
                    targetingType: $campaign->targeting_type,
                    bid: $normalized['bid'],
                    tenantId: $tenantId,
                );

                if ($bidErrors !== []) {
                    throw ValidationException::withMessages(['bid' => $bidErrors]);
                }

                $normalized['bid'] = $this->metricsCalculator->normalizeDecimal($normalized['bid'], 4);
            }
        } elseif ($entityType === 'keyword' && array_key_exists('bid', $normalized)) {
            $campaign = $this->loadCampaignForEntity($entity);
            $bidErrors = $this->ruleValidator->validateBid(
                campaignType: $campaign->campaign_type,
                targetingType: $campaign->targeting_type,
                bid: $normalized['bid'],
                tenantId: $tenantId,
            );

            if ($bidErrors !== []) {
                throw ValidationException::withMessages(['bid' => $bidErrors]);
            }

            $normalized['bid'] = $this->metricsCalculator->normalizeDecimal($normalized['bid'], 4);
        } elseif ($entityType === 'dss_line_item' && (array_key_exists('cpm_bid', $normalized) || array_key_exists('budget', $normalized))) {
            $cpmBidRaw = array_key_exists('cpm_bid', $normalized)
                ? $normalized['cpm_bid']
                : $entity->getAttribute('cpm_bid');
            $budgetRaw = array_key_exists('budget', $normalized)
                ? $normalized['budget']
                : $entity->getAttribute('budget');

            $dssErrors = $this->ruleValidator->validateDssLineItem(
                cpmBid: is_numeric($cpmBidRaw) ? $cpmBidRaw : (string) $cpmBidRaw,
                budget: is_numeric($budgetRaw) ? $budgetRaw : (string) $budgetRaw,
                tenantId: $tenantId,
            );

            if ($dssErrors !== []) {
                $errorField = match (true) {
                    ! array_key_exists('cpm_bid', $normalized) => 'budget',
                    ! array_key_exists('budget', $normalized) => 'cpm_bid',
                    str_contains(strtolower($dssErrors[0]), 'budget') && ! str_contains(strtolower($dssErrors[0]), 'cpm') => 'budget',
                    default => 'cpm_bid',
                };

                throw ValidationException::withMessages([$errorField => $dssErrors]);
            }

            if (array_key_exists('cpm_bid', $normalized)) {
                $normalized['cpm_bid'] = $this->metricsCalculator->normalizeDecimal($normalized['cpm_bid'], 4);
            }
            if (array_key_exists('budget', $normalized)) {
                $normalized['budget'] = $this->metricsCalculator->normalizeDecimal($normalized['budget'], 2);
            }
        }

        return $normalized;
    }

    private function loadCampaignForEntity(Model $entity): AdCampaign
    {
        $campaignId = (int) $entity->getAttribute('campaign_id');

        /** @var AdCampaign $campaign */
        $campaign = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): AdCampaign => AdCampaign::query()->findOrFail($campaignId),
        );

        return $campaign;
    }

    /**
     * @param  array<string, mixed>  $changedAttributes
     * @return array<string, mixed>
     */
    private function buildAdapterPayload(Model $entity, string $entityType, array $changedAttributes): array
    {
        return [
            'id' => $entity->getKey(),
            'entity_type' => $entityType,
            'external_id' => $entity->getAttribute('external_id'),
            'status' => $entity->getAttribute('status'),
            'changes' => $changedAttributes,
        ];
    }

    /**
     * @param  array<string, mixed>  $changedAttributes
     * @param  array<string, mixed>|null  $before
     */
    private function recordAnnotationIfApplicable(
        Model $entity,
        int $adAccountId,
        string $entityType,
        array $changedAttributes,
        ?array $before,
        int $tenantId,
        ?string $forcedEventType,
    ): void {
        if ($forcedEventType !== null) {
            $this->annotationRecorder->record(
                accountId: $adAccountId,
                entityType: $entityType,
                entityId: $entity->getKey(),
                eventType: $forcedEventType,
                title: sprintf('Synced %s #%s (%s)', $entityType, (string) $entity->getKey(), (string) ($entity->getAttribute('external_id') ?? '')),
                detail: ['sync_state' => $entity->getAttribute('sync_state')],
                tenantId: $tenantId,
            );

            return;
        }

        $hasBudgetChange = array_key_exists('daily_budget', $changedAttributes)
            || array_key_exists('total_budget', $changedAttributes)
            || array_key_exists('budget', $changedAttributes);
        $hasBidOrMultiplierChange = array_key_exists('bid', $changedAttributes)
            || array_key_exists('default_bid', $changedAttributes)
            || array_key_exists('cpm_bid', $changedAttributes)
            || (isset($changedAttributes['extra_attributes']) && is_array($changedAttributes['extra_attributes']) && (
                array_key_exists('placement_multipliers', $changedAttributes['extra_attributes'])
                || array_key_exists('platform_multipliers', $changedAttributes['extra_attributes'])
            ));
        $hasStatusChange = array_key_exists('status', $changedAttributes);

        if (! $hasBudgetChange && ! $hasBidOrMultiplierChange && ! $hasStatusChange) {
            return;
        }

        $eventType = match (true) {
            $hasBudgetChange => 'budget_change',
            $hasBidOrMultiplierChange => 'manual_bid_change',
            default => 'manual_status_change',
        };

        $label = (string) ($entity->getAttribute('name')
            ?? $entity->getAttribute('keyword_text')
            ?? $entity->getAttribute('title')
            ?? $entity->getAttribute('external_id')
            ?? "#{$entity->getKey()}");

        $title = match ($eventType) {
            'budget_change' => sprintf('Updated budget on %s "%s"', $entityType, Str::limit($label, 80)),
            'manual_bid_change' => sprintf('Updated bid/multipliers on %s "%s"', $entityType, Str::limit($label, 80)),
            default => sprintf('Changed status to "%s" on %s "%s"', (string) $entity->getAttribute('status'), $entityType, Str::limit($label, 80)),
        };

        $this->annotationRecorder->record(
            accountId: $adAccountId,
            entityType: $entityType,
            entityId: $entity->getKey(),
            eventType: $eventType,
            title: $title,
            detail: [
                'before' => $before !== null ? array_intersect_key($before, $changedAttributes) : null,
                'after' => $changedAttributes,
            ],
            tenantId: $tenantId,
        );
    }
}
