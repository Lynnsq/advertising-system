<?php

declare(strict_types=1);

namespace App\Http\Resources\Ads;

use App\Models\AdNegativeKeyword;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdNegativeKeyword
 */
class AdNegativeKeywordResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $campaign = $this->relationLoaded('campaign') ? $this->campaign : null;
        $adGroup = $this->relationLoaded('adGroup') ? $this->adGroup : null;

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $account?->name,
            'campaign_id' => (int) $this->campaign_id,
            'campaign_name' => $campaign?->name,
            'ad_group_id' => $this->ad_group_id !== null ? (int) $this->ad_group_id : null,
            'ad_group_name' => $adGroup?->name,
            'marketplace' => $account?->marketplace,
            'external_id' => $this->external_id,
            'keyword_text' => $this->keyword_text,
            'match_type' => $this->match_type,
            'status' => $this->status,
            'sync_state' => $this->sync_state,
            'sync_error' => $this->sync_error,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
