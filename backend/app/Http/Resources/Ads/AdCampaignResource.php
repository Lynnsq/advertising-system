<?php

declare(strict_types=1);

namespace App\Http\Resources\Ads;

use App\Models\AdCampaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdCampaign
 */
class AdCampaignResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $accountLoaded = $this->relationLoaded('adAccount');
        $account = $accountLoaded ? $this->adAccount : null;
        $storeLoaded = $account !== null && $account->relationLoaded('store');
        $ownerLoaded = $account !== null && $account->relationLoaded('owner');

        $extra = is_array($this->extra_attributes) ? $this->extra_attributes : [];
        $placementMultipliers = is_array($extra['placement_multipliers'] ?? null)
            ? $extra['placement_multipliers']
            : [];
        $platformMultipliers = is_array($extra['platform_multipliers'] ?? null)
            ? $extra['platform_multipliers']
            : [];

        $metrics = $this->resource->getAttribute('computed_metrics');

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'platform_id' => (int) $this->platform_id,
            'platform_code' => $this->relationLoaded('platform') ? $this->platform?->code : null,
            'platform_name' => $this->relationLoaded('platform') ? $this->platform?->name : null,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $account?->name,
            'ad_account_external_id' => $account?->external_id,
            'store_id' => $account !== null ? (int) $account->store_id : null,
            'store_name' => $storeLoaded ? $account->store?->name : null,
            'account_type' => $account?->account_type,
            'marketplace' => $account?->marketplace,
            'brand' => $account?->brand,
            'product_line' => $account?->product_line,
            'owner_user_id' => $account?->owner_user_id !== null ? (int) $account->owner_user_id : null,
            'owner_name' => $ownerLoaded ? $account->owner?->name : null,
            'currency' => $account?->currency,
            'external_id' => $this->external_id,
            'name' => $this->name,
            'campaign_type' => $this->campaign_type,
            'targeting_type' => $this->targeting_type,
            'status' => $this->status,
            'daily_budget' => (string) $this->daily_budget,
            'total_budget' => $this->total_budget !== null ? (string) $this->total_budget : null,
            'budget_rollover' => (bool) $this->budget_rollover,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'sync_state' => $this->sync_state,
            'sync_error' => $this->sync_error,
            'last_synced_at' => $this->last_synced_at?->utc()->toIso8601ZuluString(),
            'external_updated_at' => $this->external_updated_at?->utc()->toIso8601ZuluString(),
            'externally_modified' => (bool) ($extra['externally_modified'] ?? false),
            'external_change_summary' => $extra['external_change_summary'] ?? null,
            'extra_attributes' => $this->extra_attributes === null ? null : (object) $this->extra_attributes,
            'placement_multipliers' => (object) $placementMultipliers,
            'platform_multipliers' => (object) $platformMultipliers,
            'bidding_strategy' => isset($extra['bidding_strategy']) && is_string($extra['bidding_strategy'])
                ? $extra['bidding_strategy']
                : null,
            'ad_groups_count' => isset($this->ad_groups_count) ? (int) $this->ad_groups_count : null,
            'dss_line_items_count' => isset($this->dss_line_items_count) ? (int) $this->dss_line_items_count : null,
            'metrics' => is_array($metrics) ? $metrics : null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
