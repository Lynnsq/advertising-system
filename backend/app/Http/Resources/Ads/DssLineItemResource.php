<?php

declare(strict_types=1);

namespace App\Http\Resources\Ads;

use App\Models\DssLineItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DssLineItem
 */
class DssLineItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $campaign = $this->relationLoaded('campaign') ? $this->campaign : null;
        $creative = $this->relationLoaded('creative') ? $this->creative : null;

        $extra = is_array($this->extra_attributes) ? $this->extra_attributes : [];
        $externalUpdatedAt = $this->external_updated_at?->utc()->toIso8601ZuluString()
            ?? (isset($extra['external_updated_at']) && is_string($extra['external_updated_at']) ? $extra['external_updated_at'] : null);
        $metrics = $this->resource->getAttribute('computed_metrics');

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $account?->name,
            'marketplace' => $account?->marketplace,
            'currency' => $account?->currency,
            'campaign_id' => (int) $this->campaign_id,
            'campaign_name' => $campaign?->name,
            'creative_id' => $this->creative_id !== null ? (int) $this->creative_id : null,
            'creative_name' => $creative?->name,
            'creative_review_status' => $creative?->review_status,
            'external_id' => $this->external_id,
            'name' => $this->name,
            'billing_model' => $this->billing_model,
            'cpm_bid' => (string) $this->cpm_bid,
            'budget' => (string) $this->budget,
            'audience_segments' => is_array($this->audience_segments) ? array_values($this->audience_segments) : [],
            'placement_slots' => is_array($this->placement_slots) ? array_values($this->placement_slots) : [],
            'status' => $this->status,
            'sync_state' => $this->sync_state,
            'sync_error' => $this->sync_error,
            'last_synced_at' => $this->last_synced_at?->utc()->toIso8601ZuluString(),
            'external_updated_at' => $externalUpdatedAt,
            'externally_modified' => (bool) ($extra['externally_modified'] ?? false),
            'external_change_summary' => $extra['external_change_summary'] ?? null,
            'extra_attributes' => $this->extra_attributes === null ? null : (object) $this->extra_attributes,
            'metrics' => is_array($metrics) ? $metrics : null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
