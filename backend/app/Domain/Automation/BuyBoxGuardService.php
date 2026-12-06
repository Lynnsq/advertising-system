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
use App\Models\AdItem;
use App\Models\CatalogProduct;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class BuyBoxGuardService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly AuditLogger $auditLogger,
        private readonly EventAnnotationRecorder $annotationRecorder,
    ) {}

    /**
     * @param  list<int>|null  $productIds
     * @return array{
     *     dry_run: bool,
     *     patrolled_at: string,
     *     checked_products: int,
     *     paused_products: int,
     *     restored_products: int,
     *     paused_ad_items: int,
     *     restored_ad_items: int,
     *     skipped_manual_items: int,
     *     annotations_created: int,
     *     outcomes: list<array<string, mixed>>,
     * }
     */
    public function patrolForTenant(
        int $tenantId,
        ?User $actor = null,
        ?int $storeId = null,
        ?array $productIds = null,
        bool $dryRun = false,
    ): array {
        return $this->tenantContext->runInTenant($tenantId, function () use ($actor, $storeId, $productIds, $dryRun): array {
            $loadProducts = function () use ($storeId, $productIds): EloquentCollection {
                $query = CatalogProduct::query()->with('store')->orderBy('id');

                if ($storeId !== null) {
                    $query->where('store_id', $storeId);
                }

                if ($productIds !== null && $productIds !== []) {
                    $normalizedIds = array_values(array_unique(array_filter(
                        array_map(static fn (mixed $id): int => (int) $id, $productIds),
                        static fn (int $id): bool => $id > 0,
                    )));

                    if ($normalizedIds === []) {
                        return new EloquentCollection;
                    }

                    $query->whereIn('id', $normalizedIds);
                }

                return $query->get();
            };

            /** @var EloquentCollection<int, CatalogProduct> $products */
            $products = $actor instanceof User
                ? $loadProducts()
                : $this->dataScopeResolver->withoutAdDataScope($loadProducts);

            $outcomes = [];
            $pausedProducts = 0;
            $restoredProducts = 0;
            $pausedAdItems = 0;
            $restoredAdItems = 0;
            $skippedManualItems = 0;
            $annotationsCreated = 0;

            foreach ($products as $product) {
                if ($actor instanceof User && ! $this->scopeGuard->allowsCatalogProduct($actor, $product)) {
                    continue;
                }

                $outcome = $this->evaluateProduct($product, $actor, $dryRun);
                $outcomes[] = $outcome;

                if ($outcome['action'] === 'paused') {
                    $pausedProducts++;
                } elseif ($outcome['action'] === 'restored') {
                    $restoredProducts++;
                }

                $pausedAdItems += (int) ($outcome['paused_count'] ?? 0);
                $restoredAdItems += (int) ($outcome['restored_count'] ?? 0);
                $skippedManualItems += (int) ($outcome['skipped_manual_count'] ?? 0);
                $annotationsCreated += (int) ($outcome['annotations_created'] ?? 0);
            }

            return [
                'dry_run' => $dryRun,
                'patrolled_at' => Carbon::now('UTC')->toIso8601ZuluString() ?? '',
                'checked_products' => count($outcomes),
                'paused_products' => $pausedProducts,
                'restored_products' => $restoredProducts,
                'paused_ad_items' => $pausedAdItems,
                'restored_ad_items' => $restoredAdItems,
                'skipped_manual_items' => $skippedManualItems,
                'annotations_created' => $annotationsCreated,
                'outcomes' => $outcomes,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluateProduct(CatalogProduct $product, ?User $actor = null, bool $dryRun = false): array
    {
        $tenantId = (int) $product->tenant_id;

        return $this->tenantContext->runInTenant($tenantId, function () use ($product, $actor, $dryRun, $tenantId): array {
            if ($actor instanceof User && ! $this->scopeGuard->allowsCatalogProduct($actor, $product)) {
                return $this->buildOutcome(
                    product: $product,
                    action: 'skipped',
                    reason: 'Catalog product is outside user data scope.',
                    reasonCode: 'out_of_scope',
                    pausedCount: 0,
                    restoredCount: 0,
                    skippedManualCount: 0,
                    activeAdItemsCount: 0,
                    guardPausedAdItemsCount: 0,
                    affectedItemIds: [],
                    dryRun: $dryRun,
                    annotationsCreated: 0,
                );
            }

            $linkedItems = $this->findLinkedAdItems($product, $actor);
            $enabledItems = $linkedItems->filter(static fn (AdItem $item): bool => $item->status === 'enabled')->values();
            $pausedItems = $linkedItems->filter(static fn (AdItem $item): bool => $item->status === 'paused')->values();
            $guardPausedItems = $pausedItems->filter(static fn (AdItem $item): bool => (bool) $item->paused_by_guard)->values();
            $manualPausedItems = $pausedItems->filter(static fn (AdItem $item): bool => ! (bool) $item->paused_by_guard)->values();

            if (! (bool) $product->auto_pause_on_stockout) {
                return $this->buildOutcome(
                    product: $product,
                    action: 'skipped',
                    reason: 'Buy Box & stockout guard is disabled for this product.',
                    reasonCode: 'guard_disabled',
                    pausedCount: 0,
                    restoredCount: 0,
                    skippedManualCount: 0,
                    activeAdItemsCount: $enabledItems->count(),
                    guardPausedAdItemsCount: $guardPausedItems->count(),
                    affectedItemIds: [],
                    dryRun: $dryRun,
                    annotationsCreated: 0,
                );
            }

            $isUnhealthy = $product->stock_status === 'out_of_stock' || ! (bool) $product->has_buy_box;

            if ($isUnhealthy) {
                return $this->handleUnhealthyProduct(
                    product: $product,
                    tenantId: $tenantId,
                    actor: $actor,
                    dryRun: $dryRun,
                    enabledItems: $enabledItems,
                    guardPausedItems: $guardPausedItems,
                    manualPausedItems: $manualPausedItems,
                );
            }

            return $this->handleHealthyProduct(
                product: $product,
                tenantId: $tenantId,
                actor: $actor,
                dryRun: $dryRun,
                enabledItems: $enabledItems,
                guardPausedItems: $guardPausedItems,
                manualPausedItems: $manualPausedItems,
            );
        });
    }

    /**
     * @param  array<string, mixed>  $outcome
     * @return array{
     *     dry_run: bool,
     *     patrolled_at: string,
     *     checked_products: int,
     *     paused_products: int,
     *     restored_products: int,
     *     paused_ad_items: int,
     *     restored_ad_items: int,
     *     skipped_manual_items: int,
     *     annotations_created: int,
     *     outcomes: list<array<string, mixed>>,
     * }
     */
    public function wrapOutcomeAsPatrolResult(array $outcome): array
    {
        return [
            'dry_run' => (bool) ($outcome['dry_run'] ?? false),
            'patrolled_at' => Carbon::now('UTC')->toIso8601ZuluString() ?? '',
            'checked_products' => 1,
            'paused_products' => ($outcome['action'] ?? null) === 'paused' ? 1 : 0,
            'restored_products' => ($outcome['action'] ?? null) === 'restored' ? 1 : 0,
            'paused_ad_items' => (int) ($outcome['paused_count'] ?? 0),
            'restored_ad_items' => (int) ($outcome['restored_count'] ?? 0),
            'skipped_manual_items' => (int) ($outcome['skipped_manual_count'] ?? 0),
            'annotations_created' => (int) ($outcome['annotations_created'] ?? 0),
            'outcomes' => [$outcome],
        ];
    }

    /**
     * @param  EloquentCollection<int, AdItem>  $enabledItems
     * @param  EloquentCollection<int, AdItem>  $guardPausedItems
     * @param  EloquentCollection<int, AdItem>  $manualPausedItems
     * @return array<string, mixed>
     */
    private function handleUnhealthyProduct(
        CatalogProduct $product,
        int $tenantId,
        ?User $actor,
        bool $dryRun,
        EloquentCollection $enabledItems,
        EloquentCollection $guardPausedItems,
        EloquentCollection $manualPausedItems,
    ): array {
        $eventType = $product->stock_status === 'out_of_stock' ? 'stockout' : 'lost_buy_box';
        $reasonText = $eventType === 'stockout'
            ? sprintf('Product %s (%s) is out_of_stock.', $product->sku, $product->item_id)
            : sprintf('Product %s (%s) lost the Buy Box.', $product->sku, $product->item_id);

        if ($enabledItems->isEmpty()) {
            if (! $dryRun) {
                $product->forceFill(['last_checked_at' => Carbon::now('UTC')])->save();
            }

            return $this->buildOutcome(
                product: $product,
                action: 'unchanged',
                reason: $reasonText.' No enabled linked ad items to pause.',
                reasonCode: $eventType,
                pausedCount: 0,
                restoredCount: 0,
                skippedManualCount: $manualPausedItems->count(),
                activeAdItemsCount: 0,
                guardPausedAdItemsCount: $guardPausedItems->count(),
                affectedItemIds: [],
                dryRun: $dryRun,
                annotationsCreated: 0,
            );
        }

        if ($dryRun) {
            $affectedIds = $enabledItems->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();

            return $this->buildOutcome(
                product: $product,
                action: 'paused',
                reason: $reasonText.' Would pause '.count($affectedIds).' enabled ad item(s).',
                reasonCode: $eventType,
                pausedCount: count($affectedIds),
                restoredCount: 0,
                skippedManualCount: $manualPausedItems->count(),
                activeAdItemsCount: $enabledItems->count(),
                guardPausedAdItemsCount: $guardPausedItems->count(),
                affectedItemIds: $affectedIds,
                dryRun: true,
                annotationsCreated: 0,
            );
        }

        $runToken = (string) Str::uuid();
        $pausedIds = [];
        /** @var array<int, list<int>> $pausedByAccount */
        $pausedByAccount = [];
        $failedCount = 0;

        foreach ($enabledItems as $item) {
            $before = $item->toArray();
            $idempotencyKey = sprintf('buybox-guard:pause:%d:%d:%s', $product->id, $item->id, $runToken);

            try {
                $syncResult = $this->adapter->syncEntity(
                    entityType: 'item',
                    adAccountId: (int) $item->ad_account_id,
                    payload: [
                        'id' => (int) $item->id,
                        'external_id' => $item->external_id,
                        'status' => 'paused',
                    ],
                    idempotencyKey: $idempotencyKey,
                );

                $item->forceFill([
                    'status' => 'paused',
                    'paused_by_guard' => true,
                    'sync_state' => 'synced',
                    'sync_error' => null,
                ])->save();

                $freshItem = $item->fresh() ?? $item;

                $this->auditLogger->log(
                    module: 'automation',
                    action: 'buybox_guard_pause',
                    auditableType: AdItem::class,
                    auditableId: $item->id,
                    before: $before,
                    after: $freshItem->toArray(),
                    actorType: 'system',
                    executionStatus: 'success',
                    apiLatencyMs: $syncResult->latencyMs,
                    tenantId: $tenantId,
                    actor: $actor,
                );

                $itemIdInt = (int) $item->id;
                $accountIdInt = (int) $item->ad_account_id;
                $pausedIds[] = $itemIdInt;
                $pausedByAccount[$accountIdInt][] = $itemIdInt;
            } catch (PlatformRateLimitException|PlatformSyncException $e) {
                $failedCount++;
                $item->forceFill([
                    'sync_state' => 'failed',
                    'sync_error' => Str::limit($e->getMessage(), 490),
                ])->save();

                $freshItem = $item->fresh() ?? $item;

                $this->auditLogger->log(
                    module: 'automation',
                    action: 'buybox_guard_pause',
                    auditableType: AdItem::class,
                    auditableId: $item->id,
                    before: $before,
                    after: $freshItem->toArray(),
                    actorType: 'system',
                    executionStatus: 'failed',
                    errorMessage: $e->getMessage(),
                    tenantId: $tenantId,
                    actor: $actor,
                );
            }
        }

        $annotationsCreated = 0;
        foreach ($pausedByAccount as $accountId => $accountItemIds) {
            $title = Str::limit(
                sprintf(
                    'BuyBox Guard paused %d ad item(s) for %s (%s): %s',
                    count($accountItemIds),
                    $product->sku,
                    $product->item_id,
                    $eventType === 'stockout' ? 'out of stock' : 'lost Buy Box',
                ),
                250,
                '',
            );

            $annotation = $this->annotationRecorder->record(
                accountId: (int) $accountId,
                entityType: 'item',
                entityId: $accountItemIds[0],
                eventType: $eventType,
                title: $title,
                detail: [
                    'product_id' => (int) $product->id,
                    'sku' => $product->sku,
                    'item_id' => $product->item_id,
                    'stock_status' => $product->stock_status,
                    'has_buy_box' => (bool) $product->has_buy_box,
                    'inventory_qty' => (int) $product->inventory_qty,
                    'affected_item_ids' => $pausedIds,
                    'account_affected_item_ids' => $accountItemIds,
                ],
                actorName: 'BuyBox Guard',
                tenantId: $tenantId,
            );

            if ($annotation !== null) {
                $annotationsCreated++;
            }
        }

        $product->forceFill(['last_checked_at' => Carbon::now('UTC')])->save();

        $pausedCount = count($pausedIds);

        return $this->buildOutcome(
            product: $product,
            action: $pausedCount > 0 ? 'paused' : 'unchanged',
            reason: $pausedCount > 0
                ? sprintf('%s Paused %d ad item(s).', $reasonText, $pausedCount)
                : sprintf('%s Failed to pause %d ad item(s).', $reasonText, $failedCount),
            reasonCode: $eventType,
            pausedCount: $pausedCount,
            restoredCount: 0,
            skippedManualCount: $manualPausedItems->count(),
            activeAdItemsCount: max(0, $enabledItems->count() - $pausedCount),
            guardPausedAdItemsCount: $guardPausedItems->count() + $pausedCount,
            affectedItemIds: $pausedIds,
            dryRun: false,
            annotationsCreated: $annotationsCreated,
        );
    }

    /**
     * @param  EloquentCollection<int, AdItem>  $enabledItems
     * @param  EloquentCollection<int, AdItem>  $guardPausedItems
     * @param  EloquentCollection<int, AdItem>  $manualPausedItems
     * @return array<string, mixed>
     */
    private function handleHealthyProduct(
        CatalogProduct $product,
        int $tenantId,
        ?User $actor,
        bool $dryRun,
        EloquentCollection $enabledItems,
        EloquentCollection $guardPausedItems,
        EloquentCollection $manualPausedItems,
    ): array {
        $manualSkippedCount = $manualPausedItems->count();

        if ($guardPausedItems->isEmpty()) {
            if (! $dryRun) {
                $product->forceFill(['last_checked_at' => Carbon::now('UTC')])->save();
            }

            if ($manualSkippedCount > 0) {
                return $this->buildOutcome(
                    product: $product,
                    action: 'skipped',
                    reason: sprintf(
                        'Product %s (%s) is healthy; preserved %d manually paused ad item(s).',
                        $product->sku,
                        $product->item_id,
                        $manualSkippedCount,
                    ),
                    reasonCode: 'manual_pause_preserved',
                    pausedCount: 0,
                    restoredCount: 0,
                    skippedManualCount: $manualSkippedCount,
                    activeAdItemsCount: $enabledItems->count(),
                    guardPausedAdItemsCount: 0,
                    affectedItemIds: [],
                    dryRun: $dryRun,
                    annotationsCreated: 0,
                );
            }

            return $this->buildOutcome(
                product: $product,
                action: 'unchanged',
                reason: 'Product is in stock with Buy Box; no guard-paused ad items to restore.',
                reasonCode: 'healthy_no_paused_items',
                pausedCount: 0,
                restoredCount: 0,
                skippedManualCount: 0,
                activeAdItemsCount: $enabledItems->count(),
                guardPausedAdItemsCount: 0,
                affectedItemIds: [],
                dryRun: $dryRun,
                annotationsCreated: 0,
            );
        }

        if ($dryRun) {
            $affectedIds = $guardPausedItems->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();

            return $this->buildOutcome(
                product: $product,
                action: 'restored',
                reason: sprintf(
                    'Product %s (%s) recovered stock & Buy Box; would restore %d guard-paused ad item(s).',
                    $product->sku,
                    $product->item_id,
                    count($affectedIds),
                ),
                reasonCode: 'recovered',
                pausedCount: 0,
                restoredCount: count($affectedIds),
                skippedManualCount: $manualSkippedCount,
                activeAdItemsCount: $enabledItems->count(),
                guardPausedAdItemsCount: $guardPausedItems->count(),
                affectedItemIds: $affectedIds,
                dryRun: true,
                annotationsCreated: 0,
            );
        }

        $runToken = (string) Str::uuid();
        $restoredIds = [];
        /** @var array<int, list<int>> $restoredByAccount */
        $restoredByAccount = [];
        $failedCount = 0;

        foreach ($guardPausedItems as $item) {
            $before = $item->toArray();
            $idempotencyKey = sprintf('buybox-guard:restore:%d:%d:%s', $product->id, $item->id, $runToken);

            try {
                $syncResult = $this->adapter->syncEntity(
                    entityType: 'item',
                    adAccountId: (int) $item->ad_account_id,
                    payload: [
                        'id' => (int) $item->id,
                        'external_id' => $item->external_id,
                        'status' => 'enabled',
                    ],
                    idempotencyKey: $idempotencyKey,
                );

                $item->forceFill([
                    'status' => 'enabled',
                    'paused_by_guard' => false,
                    'sync_state' => 'synced',
                    'sync_error' => null,
                ])->save();

                $freshItem = $item->fresh() ?? $item;

                $this->auditLogger->log(
                    module: 'automation',
                    action: 'buybox_guard_restore',
                    auditableType: AdItem::class,
                    auditableId: $item->id,
                    before: $before,
                    after: $freshItem->toArray(),
                    actorType: 'system',
                    executionStatus: 'success',
                    apiLatencyMs: $syncResult->latencyMs,
                    tenantId: $tenantId,
                    actor: $actor,
                );

                $itemIdInt = (int) $item->id;
                $accountIdInt = (int) $item->ad_account_id;
                $restoredIds[] = $itemIdInt;
                $restoredByAccount[$accountIdInt][] = $itemIdInt;
            } catch (PlatformRateLimitException|PlatformSyncException $e) {
                $failedCount++;
                $item->forceFill([
                    'sync_state' => 'failed',
                    'sync_error' => Str::limit($e->getMessage(), 490),
                ])->save();

                $freshItem = $item->fresh() ?? $item;

                $this->auditLogger->log(
                    module: 'automation',
                    action: 'buybox_guard_restore',
                    auditableType: AdItem::class,
                    auditableId: $item->id,
                    before: $before,
                    after: $freshItem->toArray(),
                    actorType: 'system',
                    executionStatus: 'failed',
                    errorMessage: $e->getMessage(),
                    tenantId: $tenantId,
                    actor: $actor,
                );
            }
        }

        $annotationsCreated = 0;
        foreach ($restoredByAccount as $accountId => $accountItemIds) {
            $title = Str::limit(
                sprintf(
                    'BuyBox Guard restored %d ad item(s) after stock & Buy Box recovery on %s (%s)',
                    count($accountItemIds),
                    $product->sku,
                    $product->item_id,
                ),
                250,
                '',
            );

            $annotation = $this->annotationRecorder->record(
                accountId: (int) $accountId,
                entityType: 'item',
                entityId: $accountItemIds[0],
                eventType: 'rule_executed',
                title: $title,
                detail: [
                    'product_id' => (int) $product->id,
                    'sku' => $product->sku,
                    'item_id' => $product->item_id,
                    'stock_status' => $product->stock_status,
                    'has_buy_box' => (bool) $product->has_buy_box,
                    'affected_item_ids' => $restoredIds,
                    'account_affected_item_ids' => $accountItemIds,
                    'skipped_manual_count' => $manualSkippedCount,
                ],
                actorName: 'BuyBox Guard',
                tenantId: $tenantId,
            );

            if ($annotation !== null) {
                $annotationsCreated++;
            }
        }

        $product->forceFill(['last_checked_at' => Carbon::now('UTC')])->save();

        $restoredCount = count($restoredIds);

        return $this->buildOutcome(
            product: $product,
            action: $restoredCount > 0 ? 'restored' : 'unchanged',
            reason: $restoredCount > 0
                ? sprintf(
                    'Buy Box & stock recovered for %s (%s); restored %d ad item(s)%s.',
                    $product->sku,
                    $product->item_id,
                    $restoredCount,
                    $manualSkippedCount > 0 ? " and skipped {$manualSkippedCount} manual pause(s)" : '',
                )
                : sprintf('Failed to restore %d guard-paused ad item(s).', $failedCount),
            reasonCode: 'recovered',
            pausedCount: 0,
            restoredCount: $restoredCount,
            skippedManualCount: $manualSkippedCount,
            activeAdItemsCount: $enabledItems->count() + $restoredCount,
            guardPausedAdItemsCount: max(0, $guardPausedItems->count() - $restoredCount),
            affectedItemIds: $restoredIds,
            dryRun: false,
            annotationsCreated: $annotationsCreated,
        );
    }

    /**
     * @return EloquentCollection<int, AdItem>
     */
    private function findLinkedAdItems(CatalogProduct $product, ?User $actor): EloquentCollection
    {
        /** @var EloquentCollection<int, AdItem> $items */
        $items = $this->dataScopeResolver->withoutAdDataScope(static function () use ($product): EloquentCollection {
            return AdItem::query()
                ->where('tenant_id', (int) $product->tenant_id)
                ->where(static function ($sub) use ($product): void {
                    $sub->where('catalog_product_id', $product->id)
                        ->orWhere(static function ($fallback) use ($product): void {
                            $fallback->whereNull('catalog_product_id')
                                ->where('item_id', $product->item_id)
                                ->whereHas('adAccount', static function ($accountQuery) use ($product): void {
                                    $accountQuery->where('store_id', (int) $product->store_id);
                                });
                        });
                })
                ->orderBy('id')
                ->get();
        });

        if (! $actor instanceof User) {
            return $items;
        }

        return $items->filter(fn (AdItem $item): bool => $this->scopeGuard->allowsAdItem($actor, $item))->values();
    }

    /**
     * @param  list<int>  $affectedItemIds
     * @return array<string, mixed>
     */
    private function buildOutcome(
        CatalogProduct $product,
        string $action,
        string $reason,
        string $reasonCode,
        int $pausedCount,
        int $restoredCount,
        int $skippedManualCount,
        int $activeAdItemsCount,
        int $guardPausedAdItemsCount,
        array $affectedItemIds,
        bool $dryRun,
        int $annotationsCreated,
    ): array {
        return [
            'product_id' => (int) $product->id,
            'store_id' => (int) $product->store_id,
            'item_id' => $product->item_id,
            'sku' => $product->sku,
            'title' => $product->title,
            'stock_status' => $product->stock_status,
            'has_buy_box' => (bool) $product->has_buy_box,
            'inventory_qty' => (int) $product->inventory_qty,
            'auto_pause_on_stockout' => (bool) $product->auto_pause_on_stockout,
            'action' => $action,
            'reason' => $reason,
            'reason_code' => $reasonCode,
            'paused_count' => $pausedCount,
            'restored_count' => $restoredCount,
            'skipped_manual_count' => $skippedManualCount,
            'active_ad_items_count' => $activeAdItemsCount,
            'guard_paused_ad_items_count' => $guardPausedAdItemsCount,
            'affected_item_ids' => $affectedItemIds,
            'dry_run' => $dryRun,
            'annotations_created' => $annotationsCreated,
        ];
    }
}
