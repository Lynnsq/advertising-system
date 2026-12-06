<?php

declare(strict_types=1);

namespace App\Http\Resources\Catalog;

use App\Domain\AdPlatform\RetailReadinessEvaluator;
use App\Models\CatalogProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CatalogProduct
 */
class CatalogProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $readiness */
        $readiness = app(RetailReadinessEvaluator::class)->evaluate($this->resource);

        $guardExecution = $this->resource->getAttribute('guard_execution');

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'store_id' => (int) $this->store_id,
            'store_name' => $this->relationLoaded('store') ? $this->store?->name : null,
            'store_code' => $this->relationLoaded('store') ? $this->store?->code : null,
            'marketplace' => $this->relationLoaded('store') ? $this->store?->marketplace : null,
            'currency' => $this->relationLoaded('store') ? $this->store?->currency : null,
            'item_id' => $this->item_id,
            'sku' => $this->sku,
            'title' => $this->title,
            'brand' => $this->brand,
            'product_line' => $this->product_line,
            'category_name' => $this->category_name,
            'image_url' => $this->image_url,
            'price' => (string) $this->price,
            'inventory_qty' => (int) $this->inventory_qty,
            'stock_status' => $this->stock_status,
            'has_buy_box' => (bool) $this->has_buy_box,
            'buy_box_price' => $this->buy_box_price !== null ? (string) $this->buy_box_price : null,
            'organic_rank' => $this->organic_rank !== null ? (int) $this->organic_rank : null,
            'category_match' => (bool) $this->category_match,
            'rating' => (string) $this->rating,
            'review_count' => (int) $this->review_count,
            'listing_score' => (int) $this->listing_score,
            'retail_ready' => (bool) $readiness['retail_ready'],
            'search_ingrid_eligible' => (bool) $readiness['search_ingrid_eligible'],
            'auto_pause_on_stockout' => (bool) $this->auto_pause_on_stockout,
            'last_checked_at' => $this->last_checked_at?->utc()->toIso8601ZuluString(),
            'readiness' => $readiness,
            'active_ad_items_count' => isset($this->active_ad_items_count) ? (int) $this->active_ad_items_count : null,
            'guard_paused_ad_items_count' => isset($this->guard_paused_ad_items_count) ? (int) $this->guard_paused_ad_items_count : null,
            'guard_execution' => $this->when(is_array($guardExecution), $guardExecution),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
