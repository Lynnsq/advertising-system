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
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\CatalogProduct;
use App\Models\User;
use App\Support\MetricsCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class CampaignCloneService
{
    public function __construct(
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
     * @return array{
     *     campaign: AdCampaign,
     *     rate_limited: bool,
     *     sync_failed: bool,
     *     error_message: ?string,
     * }
     */
    public function clone(
        User $user,
        AdCampaign $sourceCampaign,
        array $payload,
        string $idempotencyKey,
        array $options = [],
    ): array {
        if (! $this->scopeGuard->allowsCampaign($user, $sourceCampaign)) {
            throw new AccessDeniedHttpException('Insufficient data scope for source campaign');
        }

        $targetAccountId = (int) ($payload['target_ad_account_id'] ?? $sourceCampaign->ad_account_id);

        $targetAccount = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::query()->find($targetAccountId),
        );

        if (! $targetAccount instanceof AdAccount) {
            throw ValidationException::withMessages([
                'target_ad_account_id' => ['Target ad account does not belong to current tenant.'],
            ]);
        }

        if (! $this->scopeGuard->allowsAdAccount($user, $targetAccount)) {
            throw new AccessDeniedHttpException('Insufficient data scope for target ad account');
        }

        $sourceAccount = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::query()->find((int) $sourceCampaign->ad_account_id),
        );

        $dailyBudgetRaw = $payload['daily_budget'] ?? $sourceCampaign->daily_budget;
        $totalBudgetRaw = array_key_exists('total_budget', $payload)
            ? $payload['total_budget']
            : $sourceCampaign->total_budget;

        $budgetErrors = $this->ruleValidator->validateCampaignBudgets(
            campaignType: $sourceCampaign->campaign_type,
            dailyBudget: is_numeric($dailyBudgetRaw) ? $dailyBudgetRaw : (string) $dailyBudgetRaw,
            totalBudget: $totalBudgetRaw === null || $totalBudgetRaw === ''
                ? null
                : (is_numeric($totalBudgetRaw) ? $totalBudgetRaw : (string) $totalBudgetRaw),
            tenantId: (int) $targetAccount->tenant_id,
        );

        if ($budgetErrors !== []) {
            throw ValidationException::withMessages(['daily_budget' => $budgetErrors]);
        }

        $dailyBudget = $this->metricsCalculator->normalizeDecimal($dailyBudgetRaw, 2);
        $totalBudget = ($totalBudgetRaw === null || $totalBudgetRaw === '')
            ? null
            : $this->metricsCalculator->normalizeDecimal($totalBudgetRaw, 2);

        $startDate = isset($payload['start_date']) && is_string($payload['start_date']) && trim($payload['start_date']) !== ''
            ? trim($payload['start_date'])
            : ($sourceCampaign->start_date?->format('Y-m-d') ?? Carbon::now('UTC')->format('Y-m-d'));

        $endDate = array_key_exists('end_date', $payload)
            ? (is_string($payload['end_date']) && trim($payload['end_date']) !== '' ? trim($payload['end_date']) : null)
            : $sourceCampaign->end_date?->format('Y-m-d');

        $includeAdGroups = (bool) ($payload['include_ad_groups'] ?? true);
        $includeItems = (bool) ($payload['include_items'] ?? true);
        $includeKeywords = (bool) ($payload['include_keywords'] ?? true);
        $includeNegativeKeywords = (bool) ($payload['include_negative_keywords'] ?? true);

        $clonedName = isset($payload['name']) && is_string($payload['name']) && trim($payload['name']) !== ''
            ? trim($payload['name'])
            : $sourceCampaign->name.' (Copy)';

        $clonedStatus = isset($payload['status']) && is_string($payload['status']) && trim($payload['status']) !== ''
            ? trim($payload['status'])
            : 'paused';

        [$clonedCampaign, $clonedGroupIds, $clonedItemIds, $clonedKeywordIds, $clonedNegIds] = DB::transaction(
            function () use (
                $sourceCampaign,
                $sourceAccount,
                $targetAccount,
                $clonedName,
                $clonedStatus,
                $dailyBudget,
                $totalBudget,
                $startDate,
                $endDate,
                $includeAdGroups,
                $includeItems,
                $includeKeywords,
                $includeNegativeKeywords,
            ): array {
                $tenantId = (int) $targetAccount->tenant_id;
                $targetAccountId = (int) $targetAccount->id;

                /** @var AdCampaign $newCampaign */
                $newCampaign = AdCampaign::query()->create([
                    'tenant_id' => $tenantId,
                    'platform_id' => (int) $targetAccount->platform_id,
                    'ad_account_id' => $targetAccountId,
                    'external_id' => $this->generateExternalId('WM-CMP'),
                    'name' => Str::limit($clonedName, 255, ''),
                    'campaign_type' => $sourceCampaign->campaign_type,
                    'targeting_type' => $sourceCampaign->targeting_type,
                    'status' => $clonedStatus,
                    'daily_budget' => $dailyBudget,
                    'total_budget' => $totalBudget,
                    'budget_rollover' => $sourceCampaign->budget_rollover,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'sync_state' => 'pending',
                    'sync_error' => null,
                    'extra_attributes' => $sourceCampaign->extra_attributes,
                ]);

                $groupMap = [];
                $createdGroupIds = [];
                $createdItemIds = [];
                $createdKeywordIds = [];
                $createdNegIds = [];

                $sourceGroups = $this->dataScopeResolver->withoutAdDataScope(
                    static fn () => AdGroup::query()
                        ->where('campaign_id', $sourceCampaign->id)
                        ->orderBy('id')
                        ->get(),
                );

                if ($includeAdGroups) {
                    foreach ($sourceGroups as $sourceGroup) {
                        /** @var AdGroup $newGroup */
                        $newGroup = AdGroup::query()->create([
                            'tenant_id' => $tenantId,
                            'ad_account_id' => $targetAccountId,
                            'campaign_id' => $newCampaign->id,
                            'external_id' => $this->generateExternalId('WM-ADG'),
                            'name' => $sourceGroup->name,
                            'status' => $sourceGroup->status,
                            'default_bid' => $sourceGroup->default_bid,
                            'sync_state' => 'pending',
                            'sync_error' => null,
                            'extra_attributes' => $sourceGroup->extra_attributes,
                        ]);

                        $groupMap[(int) $sourceGroup->id] = (int) $newGroup->id;
                        $createdGroupIds[] = (int) $newGroup->id;

                        if ($includeItems) {
                            $sourceItems = $this->dataScopeResolver->withoutAdDataScope(
                                static fn () => AdItem::query()
                                    ->where('ad_group_id', $sourceGroup->id)
                                    ->orderBy('id')
                                    ->get(),
                            );

                            foreach ($sourceItems as $sourceItem) {
                                $resolvedCatalogProductId = $this->resolveTargetCatalogProductId(
                                    $sourceItem,
                                    $sourceAccount,
                                    $targetAccount,
                                );

                                /** @var AdItem $newItem */
                                $newItem = AdItem::query()->create([
                                    'tenant_id' => $tenantId,
                                    'ad_account_id' => $targetAccountId,
                                    'campaign_id' => $newCampaign->id,
                                    'ad_group_id' => $newGroup->id,
                                    'catalog_product_id' => $resolvedCatalogProductId,
                                    'external_id' => $this->generateExternalId('WM-ITM'),
                                    'item_id' => $sourceItem->item_id,
                                    'sku' => $sourceItem->sku,
                                    'title' => $sourceItem->title,
                                    'bid' => $sourceItem->bid,
                                    'status' => $sourceItem->status,
                                    'paused_by_guard' => false,
                                    'sync_state' => 'pending',
                                    'sync_error' => null,
                                    'extra_attributes' => $sourceItem->extra_attributes,
                                ]);

                                $createdItemIds[] = (int) $newItem->id;
                            }
                        }

                        if ($includeKeywords) {
                            $sourceKeywords = $this->dataScopeResolver->withoutAdDataScope(
                                static fn () => AdKeyword::query()
                                    ->where('ad_group_id', $sourceGroup->id)
                                    ->orderBy('id')
                                    ->get(),
                            );

                            foreach ($sourceKeywords as $sourceKeyword) {
                                /** @var AdKeyword $newKeyword */
                                $newKeyword = AdKeyword::query()->create([
                                    'tenant_id' => $tenantId,
                                    'ad_account_id' => $targetAccountId,
                                    'campaign_id' => $newCampaign->id,
                                    'ad_group_id' => $newGroup->id,
                                    'external_id' => $this->generateExternalId('WM-KWD'),
                                    'keyword_text' => $sourceKeyword->keyword_text,
                                    'match_type' => $sourceKeyword->match_type,
                                    'bid' => $sourceKeyword->bid,
                                    'status' => $sourceKeyword->status,
                                    'sync_state' => 'pending',
                                    'sync_error' => null,
                                    'extra_attributes' => $sourceKeyword->extra_attributes,
                                ]);

                                $createdKeywordIds[] = (int) $newKeyword->id;
                            }
                        }
                    }
                }

                if ($includeNegativeKeywords) {
                    $sourceNegatives = $this->dataScopeResolver->withoutAdDataScope(
                        static fn () => AdNegativeKeyword::query()
                            ->where('campaign_id', $sourceCampaign->id)
                            ->orderBy('id')
                            ->get(),
                    );

                    foreach ($sourceNegatives as $sourceNeg) {
                        $targetGroupId = null;
                        if ($sourceNeg->ad_group_id !== null) {
                            if (! $includeAdGroups || ! isset($groupMap[(int) $sourceNeg->ad_group_id])) {
                                continue;
                            }
                            $targetGroupId = $groupMap[(int) $sourceNeg->ad_group_id];
                        }

                        /** @var AdNegativeKeyword $newNeg */
                        $newNeg = AdNegativeKeyword::query()->create([
                            'tenant_id' => $tenantId,
                            'ad_account_id' => $targetAccountId,
                            'campaign_id' => $newCampaign->id,
                            'ad_group_id' => $targetGroupId,
                            'external_id' => $this->generateExternalId('WM-NGK'),
                            'keyword_text' => $sourceNeg->keyword_text,
                            'match_type' => $sourceNeg->match_type,
                            'status' => $sourceNeg->status,
                            'sync_state' => 'pending',
                            'sync_error' => null,
                        ]);

                        $createdNegIds[] = (int) $newNeg->id;
                    }
                }

                return [$newCampaign, $createdGroupIds, $createdItemIds, $createdKeywordIds, $createdNegIds];
            },
        );

        try {
            $result = $this->adapter->syncEntity(
                entityType: 'campaign',
                adAccountId: (int) $targetAccount->id,
                payload: [
                    'id' => $clonedCampaign->id,
                    'external_id' => $clonedCampaign->external_id,
                    'source_campaign_id' => $sourceCampaign->id,
                    'ad_groups_count' => count($clonedGroupIds),
                    'items_count' => count($clonedItemIds),
                    'keywords_count' => count($clonedKeywordIds),
                    'negative_keywords_count' => count($clonedNegIds),
                ],
                idempotencyKey: $idempotencyKey,
                options: $options,
            );

            $now = Carbon::now('UTC');
            $clonedCampaign->forceFill([
                'sync_state' => 'synced',
                'sync_error' => null,
                'last_synced_at' => $now,
                'external_updated_at' => $now,
            ])->save();

            $this->updateChildrenSyncState($clonedGroupIds, $clonedItemIds, $clonedKeywordIds, $clonedNegIds, 'synced', null);

            $fresh = $clonedCampaign->fresh(['platform', 'adAccount.store', 'adAccount.owner']) ?? $clonedCampaign;
            $fresh->loadCount('adGroups');

            $this->auditLogger->log(
                module: 'ads',
                action: 'clone_campaign',
                auditableType: AdCampaign::class,
                auditableId: $fresh->id,
                before: ['source_campaign_id' => $sourceCampaign->id],
                after: [
                    ...$fresh->toArray(),
                    'cloned_ad_groups' => count($clonedGroupIds),
                    'cloned_items' => count($clonedItemIds),
                    'cloned_keywords' => count($clonedKeywordIds),
                    'cloned_negative_keywords' => count($clonedNegIds),
                ],
                actorType: 'human',
                executionStatus: 'success',
                apiLatencyMs: $result->latencyMs,
                tenantId: (int) $targetAccount->tenant_id,
            );

            if (! $result->replayed) {
                $this->annotationRecorder->record(
                    accountId: (int) $targetAccount->id,
                    entityType: 'campaign',
                    entityId: $fresh->id,
                    eventType: 'external_sync',
                    title: sprintf('Cloned campaign "%s" from #%d', Str::limit($fresh->name, 70), $sourceCampaign->id),
                    detail: [
                        'source_campaign_id' => $sourceCampaign->id,
                        'target_ad_account_id' => $targetAccount->id,
                    ],
                    tenantId: (int) $targetAccount->tenant_id,
                );
            }

            return [
                'campaign' => $fresh,
                'rate_limited' => false,
                'sync_failed' => false,
                'error_message' => null,
            ];
        } catch (PlatformRateLimitException $e) {
            $errorMsg = Str::limit($e->getMessage(), 490);
            $clonedCampaign->forceFill(['sync_state' => 'failed', 'sync_error' => $errorMsg])->save();
            $this->updateChildrenSyncState($clonedGroupIds, $clonedItemIds, $clonedKeywordIds, $clonedNegIds, 'failed', $errorMsg);

            $fresh = $clonedCampaign->fresh(['platform', 'adAccount.store', 'adAccount.owner']) ?? $clonedCampaign;
            $fresh->loadCount('adGroups');

            $this->auditLogger->log(
                module: 'ads',
                action: 'clone_campaign',
                auditableType: AdCampaign::class,
                auditableId: $fresh->id,
                before: ['source_campaign_id' => $sourceCampaign->id],
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: (int) $targetAccount->tenant_id,
            );

            return [
                'campaign' => $fresh,
                'rate_limited' => true,
                'sync_failed' => true,
                'error_message' => $e->getMessage(),
            ];
        } catch (PlatformSyncException $e) {
            $errorMsg = Str::limit($e->getMessage(), 490);
            $clonedCampaign->forceFill(['sync_state' => 'failed', 'sync_error' => $errorMsg])->save();
            $this->updateChildrenSyncState($clonedGroupIds, $clonedItemIds, $clonedKeywordIds, $clonedNegIds, 'failed', $errorMsg);

            $fresh = $clonedCampaign->fresh(['platform', 'adAccount.store', 'adAccount.owner']) ?? $clonedCampaign;
            $fresh->loadCount('adGroups');

            $this->auditLogger->log(
                module: 'ads',
                action: 'clone_campaign',
                auditableType: AdCampaign::class,
                auditableId: $fresh->id,
                before: ['source_campaign_id' => $sourceCampaign->id],
                after: $fresh->toArray(),
                actorType: 'human',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: (int) $targetAccount->tenant_id,
            );

            return [
                'campaign' => $fresh,
                'rate_limited' => false,
                'sync_failed' => true,
                'error_message' => $e->getMessage(),
            ];
        }
    }

    private function resolveTargetCatalogProductId(
        AdItem $sourceItem,
        ?AdAccount $sourceAccount,
        AdAccount $targetAccount,
    ): ?int {
        if ($sourceAccount !== null && (int) $sourceAccount->store_id === (int) $targetAccount->store_id) {
            return $sourceItem->catalog_product_id !== null ? (int) $sourceItem->catalog_product_id : null;
        }

        $matchedId = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?int => CatalogProduct::query()
                ->where('tenant_id', $targetAccount->tenant_id)
                ->where('store_id', $targetAccount->store_id)
                ->where('item_id', $sourceItem->item_id)
                ->value('id'),
        );

        return $matchedId !== null ? (int) $matchedId : null;
    }

    /**
     * @param  list<int>  $groupIds
     * @param  list<int>  $itemIds
     * @param  list<int>  $keywordIds
     * @param  list<int>  $negIds
     */
    private function updateChildrenSyncState(
        array $groupIds,
        array $itemIds,
        array $keywordIds,
        array $negIds,
        string $syncState,
        ?string $syncError,
    ): void {
        $this->dataScopeResolver->withoutAdDataScope(static function () use ($groupIds, $itemIds, $keywordIds, $negIds, $syncState, $syncError): void {
            $payload = ['sync_state' => $syncState, 'sync_error' => $syncError];

            if ($groupIds !== []) {
                AdGroup::query()->whereIn('id', $groupIds)->update($payload);
            }
            if ($itemIds !== []) {
                AdItem::query()->whereIn('id', $itemIds)->update($payload);
            }
            if ($keywordIds !== []) {
                AdKeyword::query()->whereIn('id', $keywordIds)->update($payload);
            }
            if ($negIds !== []) {
                AdNegativeKeyword::query()->whereIn('id', $negIds)->update($payload);
            }
        });
    }

    private function generateExternalId(string $prefix): string
    {
        return sprintf('%s-%s', $prefix, strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12)));
    }
}
