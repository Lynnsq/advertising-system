<?php

declare(strict_types=1);

namespace App\Http\Resources\Ads;

use App\Models\AdGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdGroup
 */
class AdGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $campaign = $this->relationLoaded('campaign') ? $this->campaign : null;
        $metrics = $this->resource->getAttribute('computed_metrics');

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $account?->name,
            'campaign_id' => (int) $this->campaign_id,
            'campaign_name' => $campaign?->name,
            'campaign_type' => $campaign?->campaign_type,
            'targeting_type' => $campaign?->targeting_type,
            'marketplace' => $account?->marketplace,
            'currency' => $account?->currency,
            'external_id' => $this->external_id,
            'name' => $this->name,
            'status' => $this->status,
            'default_bid' => (string) $this->default_bid,
            'sync_state' => $this->sync_state,
            'sync_error' => $this->sync_error,
            'extra_attributes' => $this->extra_attributes === null ? null : (object) $this->extra_attributes,
            'items_count' => isset($this->ad_items_count) ? (int) $this->ad_items_count : null,
            'keywords_count' => isset($this->ad_keywords_count) ? (int) $this->ad_keywords_count : null,
            'metrics' => is_array($metrics) ? $metrics : null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
