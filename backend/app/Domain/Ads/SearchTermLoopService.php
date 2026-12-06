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
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AdSearchTermMetric;
use App\Models\StoreDailySale;
use App\Models\User;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SearchTermLoopService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly AdRequestContext $requestContext,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly CurrencyConverter $currencyConverter,
        private readonly WalmartRuleValidator $ruleValidator,
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int},
     * }
     */
    public function list(
        array $filters,
        string $window,
        string $displayCurrency,
    ): array {
        $tenantId = $this->tenantContext->tenantId();
        $targetCurrency = strtoupper(trim($displayCurrency));
        [$resolvedFrom, $resolvedTo] = $this->requestContext->resolveDateRange(
            isset($filters['date_from']) && is_string($filters['date_from']) ? $filters['date_from'] : null,
            isset($filters['date_to']) && is_string($filters['date_to']) ? $filters['date_to'] : null,
            'ad_search_term_metrics',
        );

        $query = AdSearchTermMetric::query()
            ->select([
                'account_id',
                'campaign_id',
                'ad_group_id',
                'search_term',
                'source_type',
                'source_keyword_id',
                'harvested_status',
                'currency',
            ])
            ->selectRaw('SUM(impressions) AS impressions')
            ->selectRaw('SUM(clicks) AS clicks')
            ->selectRaw('SUM(spend) AS spend')
            ->selectRaw("SUM(sales_{$window}) AS sales")
            ->selectRaw("SUM(orders_{$window}) AS orders")
            ->whereBetween('metric_date', [$resolvedFrom, $resolvedTo])
            ->groupBy([
                'account_id',
                'campaign_id',
                'ad_group_id',
                'search_term',
                'source_type',
                'source_keyword_id',
                'harvested_status',
                'currency',
            ]);

        $this->applyListFilters($query, $filters);

        $rawRows = $query->get();

        /** @var array<string, array<string, mixed>> $merged */
        $merged = [];
        $accountIds = [];
        $campaignIds = [];
        $adGroupIds = [];
        $sourceKeywordIds = [];

        foreach ($rawRows as $row) {
            $accountId = (int) $row->account_id;
            $campaignId = (int) $row->campaign_id;
            $adGroupId = (int) $row->ad_group_id;
            $sourceKeywordId = $row->source_keyword_id !== null ? (int) $row->source_keyword_id : null;
            $searchTerm = (string) $row->search_term;
            $sourceType = (string) $row->source_type;
            $harvestedStatus = (string) $row->harvested_status;
            $rowCurrency = strtoupper(trim((string) $row->currency));

            $accountIds[$accountId] = $accountId;
            $campaignIds[$campaignId] = $campaignId;
            $adGroupIds[$adGroupId] = $adGroupId;
            if ($sourceKeywordId !== null) {
                $sourceKeywordIds[$sourceKeywordId] = $sourceKeywordId;
            }

            $groupKey = implode('|', [
                $accountId,
                $campaignId,
                $adGroupId,
                $searchTerm,
                $sourceType,
                $sourceKeywordId ?? 0,
                $harvestedStatus,
            ]);

            $convertedSpend = $this->convertCurrencyAmount(
                (string) $row->spend,
                $rowCurrency,
                $targetCurrency,
                $tenantId,
                $resolvedTo,
                2,
            );
            $convertedSales = $this->convertCurrencyAmount(
                (string) $row->sales,
                $rowCurrency,
                $targetCurrency,
                $tenantId,
                $resolvedTo,
                2,
            );

            if (! isset($merged[$groupKey])) {
                $merged[$groupKey] = [
                    'account_id' => $accountId,
                    'campaign_id' => $campaignId,
                    'ad_group_id' => $adGroupId,
                    'search_term' => $searchTerm,
                    'source_type' => $sourceType,
                    'source_keyword_id' => $sourceKeywordId,
                    'harvested_status' => $harvestedStatus,
                    'impressions' => 0,
                    'clicks' => 0,
                    'spend' => '0.00',
                    'sales' => '0.00',
                    'orders' => 0,
                ];
            }

            $merged[$groupKey]['impressions'] += (int) $row->impressions;
            $merged[$groupKey]['clicks'] += (int) $row->clicks;
            $merged[$groupKey]['orders'] += (int) $row->orders;
            $merged[$groupKey]['spend'] = bcadd($merged[$groupKey]['spend'], $convertedSpend, 2);
            $merged[$groupKey]['sales'] = bcadd($merged[$groupKey]['sales'], $convertedSales, 2);
        }

        $accounts = $accountIds === []
            ? []
            : $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdAccount::query()
                    ->whereIn('id', array_values($accountIds))
                    ->get(['id', 'name', 'store_id'])
                    ->keyBy('id')
                    ->all(),
            );

        $campaigns = $campaignIds === []
            ? []
            : $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdCampaign::query()
                    ->whereIn('id', array_values($campaignIds))
                    ->pluck('name', 'id')
                    ->all(),
            );

        $adGroups = $adGroupIds === []
            ? []
            : $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdGroup::query()
                    ->whereIn('id', array_values($adGroupIds))
                    ->pluck('name', 'id')
                    ->all(),
            );

        $sourceKeywords = $sourceKeywordIds === []
            ? []
            : $this->dataScopeResolver->withoutAdDataScope(
                static fn (): array => AdKeyword::query()
                    ->whereIn('id', array_values($sourceKeywordIds))
                    ->pluck('keyword_text', 'id')
                    ->all(),
            );

        $storeTotals = $this->resolveStoreTotalSales(
            $accounts,
            $resolvedFrom,
            $resolvedTo,
            $targetCurrency,
            $tenantId,
        );

        $minClicks = isset($filters['min_clicks']) && is_numeric($filters['min_clicks'])
            ? (int) $filters['min_clicks']
            : null;
        $minOrders = isset($filters['min_orders']) && is_numeric($filters['min_orders'])
            ? (int) $filters['min_orders']
            : null;
        $minSpend = isset($filters['min_spend']) && is_numeric($filters['min_spend'])
            ? $this->metricsCalculator->normalizeDecimal($filters['min_spend'], 2)
            : null;

        $computedRows = [];
        foreach ($merged as $entry) {
            if ($minClicks !== null && $entry['clicks'] < $minClicks) {
                continue;
            }
            if ($minOrders !== null && $entry['orders'] < $minOrders) {
                continue;
            }
            if ($minSpend !== null && bccomp($entry['spend'], $minSpend, 2) < 0) {
                continue;
            }

            $account = $accounts[$entry['account_id']] ?? null;
            $storeId = $account instanceof AdAccount ? (int) $account->store_id : null;
            $storeTotalSales = $storeId !== null ? ($storeTotals[$storeId] ?? null) : null;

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
                $storeTotalSales,
            );

            $metricSummary = [
                ...$computed,
                'currency' => $targetCurrency,
                'window' => $window,
                'store_total_sales' => $storeTotalSales,
            ];

            $computedRows[] = [
                'tenant_id' => $tenantId !== null ? (int) $tenantId : null,
                'account_id' => $entry['account_id'],
                'ad_account_id' => $entry['account_id'],
                'ad_account_name' => $account instanceof AdAccount ? $account->name : null,
                'campaign_id' => $entry['campaign_id'],
                'campaign_name' => $campaigns[$entry['campaign_id']] ?? null,
                'ad_group_id' => $entry['ad_group_id'],
                'ad_group_name' => $adGroups[$entry['ad_group_id']] ?? null,
                'search_term' => $entry['search_term'],
                'source_type' => $entry['source_type'],
                'source_keyword_id' => $entry['source_keyword_id'],
                'source_keyword_text' => $entry['source_keyword_id'] !== null
                    ? ($sourceKeywords[$entry['source_keyword_id']] ?? null)
                    : null,
                'currency' => $targetCurrency,
                'harvested_status' => $entry['harvested_status'],
                'impressions' => $computed['impressions'],
                'clicks' => $computed['clicks'],
                'spend' => $computed['spend'],
                'sales' => $computed['sales'],
                'advertised_sales' => $computed['advertised_sales'],
                'other_sales' => $computed['other_sales'],
                'orders' => $computed['orders'],
                'units' => $computed['units'],
                'roas' => $computed['roas'],
                'acos' => $computed['acos'],
                'tacos' => $computed['tacos'],
                'ctr' => $computed['ctr'],
                'cpc' => $computed['cpc'],
                'cvr' => $computed['cvr'],
                'metrics' => $metricSummary,
            ];
        }

        $sortBy = is_string($filters['sort_by'] ?? null) && trim((string) $filters['sort_by']) !== ''
            ? strtolower(trim((string) $filters['sort_by']))
            : 'spend';
        $sortDir = is_string($filters['sort_dir'] ?? null) && strtolower(trim((string) $filters['sort_dir'])) === 'asc'
            ? 'asc'
            : 'desc';

        $computedRows = $this->sortRows($computedRows, $sortBy, $sortDir);

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = count($computedRows);
        $offset = ($page - 1) * $perPage;
        $sliced = array_slice($computedRows, $offset, $perPage);

        $paginator = new LengthAwarePaginator($sliced, $total, $perPage, $page);

        return [
            'items' => $sliced,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     * @return array{
     *     processed: int,
     *     created_count: int,
     *     skipped_count: int,
     *     created_keywords: list<AdKeyword>,
     * }
     */
    public function harvest(
        User $user,
        array $payload,
        string $idempotencyKey,
        array $options = [],
    ): array {
        $tenantId = (int) $this->tenantContext->tenantId();
        $defaultTargetGroupId = isset($payload['target_ad_group_id']) ? (int) $payload['target_ad_group_id'] : null;
        $defaultMatchType = isset($payload['match_type']) && is_string($payload['match_type'])
            ? strtolower(trim($payload['match_type']))
            : 'exact';
        $defaultBid = $payload['bid'] ?? null;

        /** @var list<array<string, mixed>> $items */
        $items = (array) ($payload['items'] ?? []);
        if ($items === []) {
            throw ValidationException::withMessages(['items' => ['At least one search term item is required.']]);
        }

        $processed = 0;
        $createdCount = 0;
        $skippedCount = 0;
        $createdKeywords = [];

        foreach ($items as $idx => $entry) {
            $searchTerm = trim((string) ($entry['search_term'] ?? ''));
            if ($searchTerm === '') {
                throw ValidationException::withMessages(["items.{$idx}.search_term" => ['Search term is required.']]);
            }

            $targetGroupId = (int) ($entry['target_ad_group_id'] ?? $defaultTargetGroupId ?? 0);
            if ($targetGroupId <= 0) {
                throw ValidationException::withMessages(["items.{$idx}.target_ad_group_id" => ['Target ad group is required.']]);
            }

            $targetGroup = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdGroup => AdGroup::query()->with('campaign')->find($targetGroupId),
            );

            if (! $targetGroup instanceof AdGroup || ! $targetGroup->campaign instanceof AdCampaign) {
                throw ValidationException::withMessages([
                    'target_ad_group_id' => ['Selected target ad group does not belong to current tenant.'],
                ]);
            }

            if (! $this->scopeGuard->allowsAdGroup($user, $targetGroup)) {
                throw new AccessDeniedHttpException('Insufficient data scope for target ad group.');
            }

            if ($targetGroup->campaign->targeting_type === 'auto') {
                throw ValidationException::withMessages([
                    'target_ad_group_id' => ['Target ad group must belong to a manual campaign (cannot harvest into an auto campaign).'],
                ]);
            }

            $sourceGroupIdRaw = $entry['source_ad_group_id'] ?? $entry['ad_group_id'] ?? null;
            $sourceGroupId = is_numeric($sourceGroupIdRaw) && (int) $sourceGroupIdRaw > 0 ? (int) $sourceGroupIdRaw : null;
            if ($sourceGroupId !== null) {
                $sourceGroup = $this->dataScopeResolver->withoutAdDataScope(
                    static fn (): ?AdGroup => AdGroup::query()->find($sourceGroupId),
                );
                if (! $sourceGroup instanceof AdGroup) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.source_ad_group_id" => ['Source ad group does not belong to current tenant.'],
                    ]);
                }
                if (! $this->scopeGuard->allowsAdGroup($user, $sourceGroup)) {
                    throw new AccessDeniedHttpException('Insufficient data scope for source ad group.');
                }
            }

            $matchType = isset($entry['match_type']) && is_string($entry['match_type'])
                ? strtolower(trim($entry['match_type']))
                : $defaultMatchType;

            if (! in_array($matchType, ['exact', 'phrase', 'broad'], true)) {
                throw ValidationException::withMessages(["items.{$idx}.match_type" => ['Invalid keyword match type.']]);
            }

            $bidRaw = $entry['bid'] ?? $defaultBid ?? $targetGroup->default_bid;
            $bidErrors = $this->ruleValidator->validateBid(
                campaignType: $targetGroup->campaign->campaign_type,
                targetingType: $targetGroup->campaign->targeting_type,
                bid: is_numeric($bidRaw) ? $bidRaw : (string) $bidRaw,
                tenantId: $tenantId,
            );

            if ($bidErrors !== []) {
                throw ValidationException::withMessages(['bid' => $bidErrors]);
            }

            $normalizedBid = $this->metricsCalculator->normalizeDecimal($bidRaw, 4);

            $existingKeyword = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdKeyword => AdKeyword::query()
                    ->where('ad_group_id', $targetGroup->id)
                    ->where('keyword_text', $searchTerm)
                    ->where('match_type', $matchType)
                    ->first(),
            );

            if ($existingKeyword instanceof AdKeyword) {
                $skippedCount++;
                $keywordModel = $existingKeyword;
            } else {
                /** @var AdKeyword $keywordModel */
                $keywordModel = AdKeyword::query()->create([
                    'tenant_id' => $tenantId,
                    'ad_account_id' => (int) $targetGroup->ad_account_id,
                    'campaign_id' => (int) $targetGroup->campaign_id,
                    'ad_group_id' => (int) $targetGroup->id,
                    'external_id' => sprintf('WM-KWD-%s', strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12))),
                    'keyword_text' => Str::limit($searchTerm, 255, ''),
                    'match_type' => $matchType,
                    'bid' => $normalizedBid,
                    'status' => 'enabled',
                    'sync_state' => 'pending',
                    'sync_error' => null,
                    'extra_attributes' => [
                        'harvested_from_search_term' => true,
                        'source_ad_group_id' => $sourceGroupId,
                    ],
                ]);

                try {
                    $syncResult = $this->adapter->syncEntity(
                        entityType: 'keyword',
                        adAccountId: (int) $targetGroup->ad_account_id,
                        payload: [
                            'id' => $keywordModel->id,
                            'external_id' => $keywordModel->external_id,
                            'keyword_text' => $keywordModel->keyword_text,
                            'match_type' => $keywordModel->match_type,
                            'bid' => $keywordModel->bid,
                        ],
                        idempotencyKey: "{$idempotencyKey}:harvest:{$idx}",
                        options: $options,
                    );

                    $keywordModel->forceFill(['sync_state' => 'synced', 'sync_error' => null])->save();
                    if (! $syncResult->replayed) {
                        $this->annotationRecorder->record(
                            accountId: (int) $targetGroup->ad_account_id,
                            entityType: 'keyword',
                            entityId: $keywordModel->id,
                            eventType: 'manual_bid_change',
                            title: sprintf('Harvested search term "%s" (%s)', Str::limit($searchTerm, 60), $matchType),
                            detail: ['target_ad_group_id' => $targetGroup->id, 'bid' => $normalizedBid],
                            actorName: $user->name,
                            tenantId: $tenantId,
                        );
                    }
                } catch (PlatformRateLimitException|PlatformSyncException $e) {
                    $keywordModel->forceFill([
                        'sync_state' => 'failed',
                        'sync_error' => Str::limit($e->getMessage(), 490),
                    ])->save();
                }

                $createdCount++;
                $createdKeywords[] = $keywordModel->fresh(['adAccount', 'campaign', 'adGroup']) ?? $keywordModel;
            }

            $metricUpdateQuery = $this->dataScopeResolver->withoutAdDataScope(
                static fn () => AdSearchTermMetric::query()->where('search_term', $searchTerm),
            );

            if ($sourceGroupId !== null) {
                $metricUpdateQuery->where('ad_group_id', $sourceGroupId);
            } else {
                $metricUpdateQuery->where('account_id', (int) $targetGroup->ad_account_id);
            }

            $metricUpdateQuery->update(['harvested_status' => 'harvested']);

            $this->auditLogger->log(
                module: 'ads',
                action: 'harvest_search_term',
                auditableType: AdKeyword::class,
                auditableId: $keywordModel->id,
                after: [
                    'search_term' => $searchTerm,
                    'source_ad_group_id' => $sourceGroupId,
                    'target_ad_group_id' => (int) $targetGroup->id,
                    'match_type' => $matchType,
                    'bid' => $normalizedBid,
                ],
                actorType: 'human',
                executionStatus: 'success',
                tenantId: $tenantId,
                actor: $user,
            );

            $processed++;
        }

        return [
            'processed' => $processed,
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'created_keywords' => $createdKeywords,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     * @return array{
     *     processed: int,
     *     created_count: int,
     *     skipped_count: int,
     *     created_negative_keywords: list<AdNegativeKeyword>,
     * }
     */
    public function negate(
        User $user,
        array $payload,
        string $idempotencyKey,
        array $options = [],
    ): array {
        $tenantId = (int) $this->tenantContext->tenantId();
        $defaultLevel = isset($payload['level']) && is_string($payload['level']) ? strtolower(trim($payload['level'])) : null;
        $defaultCampaignId = isset($payload['campaign_id']) ? (int) $payload['campaign_id'] : null;
        $defaultAdGroupId = isset($payload['ad_group_id']) && $payload['ad_group_id'] !== null ? (int) $payload['ad_group_id'] : null;
        $defaultMatchType = isset($payload['match_type']) && is_string($payload['match_type'])
            ? strtolower(trim($payload['match_type']))
            : 'negative_exact';

        /** @var list<array<string, mixed>> $items */
        $items = (array) ($payload['items'] ?? []);
        if ($items === []) {
            throw ValidationException::withMessages(['items' => ['At least one search term item is required.']]);
        }

        $processed = 0;
        $createdCount = 0;
        $skippedCount = 0;
        $createdNegativeKeywords = [];

        foreach ($items as $idx => $entry) {
            $searchTerm = trim((string) ($entry['search_term'] ?? ''));
            if ($searchTerm === '') {
                throw ValidationException::withMessages(["items.{$idx}.search_term" => ['Search term is required.']]);
            }

            $entryAdGroupId = array_key_exists('ad_group_id', $entry)
                ? ($entry['ad_group_id'] !== null ? (int) $entry['ad_group_id'] : null)
                : $defaultAdGroupId;

            $level = $defaultLevel ?? ($entryAdGroupId !== null ? 'ad_group' : 'campaign');
            $targetAdGroupId = $level === 'ad_group' ? $entryAdGroupId : null;

            $adAccountId = 0;
            $campaignId = isset($entry['campaign_id']) ? (int) $entry['campaign_id'] : $defaultCampaignId;

            if ($targetAdGroupId !== null) {
                $adGroup = $this->dataScopeResolver->withoutAdDataScope(
                    static fn (): ?AdGroup => AdGroup::query()->find($targetAdGroupId),
                );
                if (! $adGroup instanceof AdGroup) {
                    throw ValidationException::withMessages(['ad_group_id' => ['Selected ad group does not belong to current tenant.']]);
                }
                if (! $this->scopeGuard->allowsAdGroup($user, $adGroup)) {
                    throw new AccessDeniedHttpException('Insufficient data scope for target ad group.');
                }
                $campaignId = (int) $adGroup->campaign_id;
                $adAccountId = (int) $adGroup->ad_account_id;
            } else {
                if ($campaignId === null || $campaignId <= 0) {
                    throw ValidationException::withMessages(['campaign_id' => ['Target campaign is required for campaign-level negatives.']]);
                }
                $campaign = $this->dataScopeResolver->withoutAdDataScope(
                    static fn (): ?AdCampaign => AdCampaign::query()->find($campaignId),
                );
                if (! $campaign instanceof AdCampaign) {
                    throw ValidationException::withMessages(['campaign_id' => ['Selected campaign does not belong to current tenant.']]);
                }
                if (! $this->scopeGuard->allowsCampaign($user, $campaign)) {
                    throw new AccessDeniedHttpException('Insufficient data scope for target campaign.');
                }
                $adAccountId = (int) $campaign->ad_account_id;
            }

            $matchType = isset($entry['match_type']) && is_string($entry['match_type'])
                ? strtolower(trim($entry['match_type']))
                : $defaultMatchType;

            if (! in_array($matchType, ['negative_exact', 'negative_phrase'], true)) {
                throw ValidationException::withMessages(["items.{$idx}.match_type" => ['Invalid negative match type.']]);
            }

            $existingQuery = $this->dataScopeResolver->withoutAdDataScope(
                static fn () => AdNegativeKeyword::query()
                    ->where('campaign_id', $campaignId)
                    ->where('keyword_text', $searchTerm)
                    ->where('match_type', $matchType),
            );
            if ($targetAdGroupId === null) {
                $existingQuery->whereNull('ad_group_id');
            } else {
                $existingQuery->where('ad_group_id', $targetAdGroupId);
            }

            $existingNeg = $existingQuery->first();

            if ($existingNeg instanceof AdNegativeKeyword) {
                $skippedCount++;
                $negModel = $existingNeg;
            } else {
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
                            'id' => $negModel->id,
                            'external_id' => $negModel->external_id,
                            'keyword_text' => $negModel->keyword_text,
                            'match_type' => $negModel->match_type,
                        ],
                        idempotencyKey: "{$idempotencyKey}:negate:{$idx}",
                        options: $options,
                    );

                    $negModel->forceFill(['sync_state' => 'synced', 'sync_error' => null])->save();
                    if (! $syncResult->replayed) {
                        $this->annotationRecorder->record(
                            accountId: $adAccountId,
                            entityType: 'negative_keyword',
                            entityId: $negModel->id,
                            eventType: 'manual_status_change',
                            title: sprintf('Negated search term "%s" (%s)', Str::limit($searchTerm, 60), $matchType),
                            detail: ['campaign_id' => $campaignId, 'ad_group_id' => $targetAdGroupId],
                            actorName: $user->name,
                            tenantId: $tenantId,
                        );
                    }
                } catch (PlatformRateLimitException|PlatformSyncException $e) {
                    $negModel->forceFill([
                        'sync_state' => 'failed',
                        'sync_error' => Str::limit($e->getMessage(), 490),
                    ])->save();
                }

                $createdCount++;
                $createdNegativeKeywords[] = $negModel->fresh(['adAccount', 'campaign', 'adGroup']) ?? $negModel;
            }

            $metricUpdateQuery = $this->dataScopeResolver->withoutAdDataScope(
                static fn () => AdSearchTermMetric::query()->where('search_term', $searchTerm),
            );
            if ($entryAdGroupId !== null) {
                $metricUpdateQuery->where('ad_group_id', $entryAdGroupId);
            } else {
                $metricUpdateQuery->where('campaign_id', $campaignId);
            }
            $metricUpdateQuery->update(['harvested_status' => 'negated']);

            $this->auditLogger->log(
                module: 'ads',
                action: 'negate_search_term',
                auditableType: AdNegativeKeyword::class,
                auditableId: $negModel->id,
                after: [
                    'search_term' => $searchTerm,
                    'campaign_id' => $campaignId,
                    'ad_group_id' => $targetAdGroupId,
                    'match_type' => $matchType,
                ],
                actorType: 'human',
                executionStatus: 'success',
                tenantId: $tenantId,
                actor: $user,
            );

            $processed++;
        }

        return [
            'processed' => $processed,
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'created_negative_keywords' => $createdNegativeKeywords,
        ];
    }

    /**
     * @param  Builder<AdSearchTermMetric>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyListFilters(mixed $query, array $filters): void
    {
        $accountId = $filters['ad_account_id'] ?? $filters['account_id'] ?? null;
        if (is_numeric($accountId) && (int) $accountId > 0) {
            $query->where('account_id', (int) $accountId);
        }

        if (is_numeric($filters['campaign_id'] ?? null) && (int) $filters['campaign_id'] > 0) {
            $query->where('campaign_id', (int) $filters['campaign_id']);
        }

        if (is_numeric($filters['ad_group_id'] ?? null) && (int) $filters['ad_group_id'] > 0) {
            $query->where('ad_group_id', (int) $filters['ad_group_id']);
        }

        if (is_string($filters['source_type'] ?? null) && trim((string) $filters['source_type']) !== '') {
            $query->where('source_type', strtolower(trim((string) $filters['source_type'])));
        }

        if (is_string($filters['harvested_status'] ?? null) && trim((string) $filters['harvested_status']) !== '') {
            $query->where('harvested_status', strtolower(trim((string) $filters['harvested_status'])));
        }

        if (is_string($filters['keyword'] ?? null) && trim((string) $filters['keyword']) !== '') {
            $term = '%'.trim((string) $filters['keyword']).'%';
            $query->where('search_term', 'like', $term);
        }

        $hasAccountFilters = (is_numeric($filters['platform_id'] ?? null) && (int) $filters['platform_id'] > 0)
            || (is_numeric($filters['store_id'] ?? null) && (int) $filters['store_id'] > 0)
            || (is_string($filters['account_type'] ?? null) && trim((string) $filters['account_type']) !== '')
            || (is_string($filters['marketplace'] ?? null) && trim((string) $filters['marketplace']) !== '')
            || (is_string($filters['brand'] ?? null) && trim((string) $filters['brand']) !== '')
            || (is_string($filters['product_line'] ?? null) && trim((string) $filters['product_line']) !== '')
            || (is_numeric($filters['owner_user_id'] ?? null) && (int) $filters['owner_user_id'] > 0);

        if ($hasAccountFilters) {
            $query->whereHas('adAccount', static function ($sub) use ($filters): void {
                if (is_numeric($filters['platform_id'] ?? null) && (int) $filters['platform_id'] > 0) {
                    $sub->where('platform_id', (int) $filters['platform_id']);
                }
                if (is_numeric($filters['store_id'] ?? null) && (int) $filters['store_id'] > 0) {
                    $sub->where('store_id', (int) $filters['store_id']);
                }
                if (is_string($filters['account_type'] ?? null) && trim((string) $filters['account_type']) !== '') {
                    $sub->where('account_type', trim((string) $filters['account_type']));
                }
                if (is_string($filters['marketplace'] ?? null) && trim((string) $filters['marketplace']) !== '') {
                    $sub->where('marketplace', strtoupper(trim((string) $filters['marketplace'])));
                }
                if (is_string($filters['brand'] ?? null) && trim((string) $filters['brand']) !== '') {
                    $sub->where('brand', 'like', '%'.trim((string) $filters['brand']).'%');
                }
                if (is_string($filters['product_line'] ?? null) && trim((string) $filters['product_line']) !== '') {
                    $sub->where('product_line', 'like', '%'.trim((string) $filters['product_line']).'%');
                }
                if (is_numeric($filters['owner_user_id'] ?? null) && (int) $filters['owner_user_id'] > 0) {
                    $sub->where('owner_user_id', (int) $filters['owner_user_id']);
                }
            });
        }

        if (is_string($filters['campaign_type'] ?? null) && trim((string) $filters['campaign_type']) !== '') {
            $campaignType = trim((string) $filters['campaign_type']);
            $query->whereHas('campaign', static function ($sub) use ($campaignType): void {
                $sub->where('campaign_type', $campaignType);
            });
        }

        if (is_string($filters['targeting_type'] ?? null) && trim((string) $filters['targeting_type']) !== '') {
            $targetingType = trim((string) $filters['targeting_type']);
            $query->whereHas('campaign', static function ($sub) use ($targetingType): void {
                $sub->where('targeting_type', $targetingType);
            });
        }
    }

    /**
     * @param  array<int, AdAccount>  $accounts
     * @return array<int, string>
     */
    private function resolveStoreTotalSales(
        array $accounts,
        string $dateFrom,
        string $dateTo,
        string $targetCurrency,
        ?int $tenantId,
    ): array {
        $storeIds = array_values(array_unique(array_filter(
            array_map(static fn (AdAccount $acc): int => (int) $acc->store_id, array_values($accounts)),
            static fn (int $id): bool => $id > 0,
        )));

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
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, string $sortBy, string $sortDir): array
    {
        $descending = $sortDir !== 'asc';
        $decimalFields = ['spend', 'sales', 'advertised_sales', 'other_sales', 'roas', 'acos', 'tacos', 'ctr', 'cpc', 'cvr'];
        $intFields = ['impressions', 'clicks', 'orders', 'units'];

        usort($rows, static function (array $left, array $right) use ($sortBy, $descending, $decimalFields, $intFields): int {
            if (in_array($sortBy, $decimalFields, true)) {
                $cmp = bccomp((string) ($left[$sortBy] ?? '0'), (string) ($right[$sortBy] ?? '0'), 4);
            } elseif (in_array($sortBy, $intFields, true)) {
                $cmp = (int) ($left[$sortBy] ?? 0) <=> (int) ($right[$sortBy] ?? 0);
            } else {
                $cmp = strcmp((string) ($left[$sortBy] ?? ''), (string) ($right[$sortBy] ?? ''));
            }

            if ($cmp === 0) {
                $cmp = strcmp((string) $left['search_term'], (string) $right['search_term']);
            }

            return $descending ? -$cmp : $cmp;
        });

        return $rows;
    }
}
