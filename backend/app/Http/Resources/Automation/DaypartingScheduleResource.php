<?php

declare(strict_types=1);

namespace App\Http\Resources\Automation;

use App\Models\DaypartingSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DaypartingSchedule
 */
class DaypartingScheduleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $adAccount = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $campaign = $this->relationLoaded('campaign') ? $this->campaign : null;

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $adAccount?->name,
            'campaign_id' => (int) $this->campaign_id,
            'campaign_name' => $campaign?->name,
            'campaign_type' => $campaign?->campaign_type,
            'campaign_status' => $campaign?->status,
            'name' => $this->name,
            'timezone' => $this->timezone,
            'mode' => $this->mode,
            'hourly_matrix' => $this->hourly_matrix,
            'base_daily_budget' => $this->base_daily_budget !== null ? (string) $this->base_daily_budget : null,
            'base_bid_snapshot' => $this->base_bid_snapshot,
            'last_applied_multiplier' => $this->last_applied_multiplier !== null ? (string) $this->last_applied_multiplier : null,
            'is_enabled' => (bool) $this->is_enabled,
            'last_applied_hour' => $this->last_applied_hour,
            'last_applied_at' => $this->last_applied_at?->utc()->toIso8601ZuluString(),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
