<?php

declare(strict_types=1);

namespace App\Http\Resources\Ads;

use App\Domain\AdPlatform\RetailReadinessEvaluator;
use App\Http\Resources\Catalog\CatalogProductResource;
use App\Models\AdItem;
use App\Models\CatalogProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdItem
 */
class AdItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $campaign = $this->relationLoaded('campaign') ? $this->campaign : null;
        $adGroup = $this->relationLoaded('adGroup') ? $this->adGroup : null;
        $catalogProduct = $this->relationLoaded('catalogProduct') ? $this->catalogProduct : null;

        $readiness = $this->resource->getAttribute('computed_readiness');
        if (! is_array($readiness) && $catalogProduct instanceof CatalogProduct) {
            $readiness = app(RetailReadinessEvaluator::class)->evaluate($catalogProduct);
        }

        $readinessWarnings = is_array($readiness) && is_array($readiness['warnings'] ?? null)
            ? array_values($readiness['warnings'])
            : [];

        $metrics = $this->resource->getAttribute('computed_metrics');

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $account?->name,
            'campaign_id' => (int) $this->campaign_id,
            'campaign_name' => $campaign?->name,
            'ad_group_id' => (int) $this->ad_group_id,
            'ad_group_name' => $adGroup?->name,
            'catalog_product_id' => $this->catalog_product_id !== null ? (int) $this->catalog_product_id : null,
            'catalog_product' => $catalogProduct instanceof CatalogProduct
                ? (new CatalogProductResource($catalogProduct))->resolve($request)
                : null,
            'readiness' => $readiness,
            'readiness_warnings' => $readinessWarnings,
            'marketplace' => $account?->marketplace,
            'currency' => $account?->currency,
            'external_id' => $this->external_id,
            'item_id' => $this->item_id,
            'sku' => $this->sku,
            'title' => $this->title,
            'bid' => $this->bid !== null ? (string) $this->bid : null,
            'status' => $this->status,
            'paused_by_guard' => (bool) $this->paused_by_guard,
            'sync_state' => $this->sync_state,
            'sync_error' => $this->sync_error,
            'extra_attributes' => $this->extra_attributes === null ? null : (object) $this->extra_attributes,
            'metrics' => is_array($metrics) ? $metrics : null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
