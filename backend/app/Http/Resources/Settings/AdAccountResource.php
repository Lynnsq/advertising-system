<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Models\AdAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdAccount
 */
class AdAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'platform_id' => (int) $this->platform_id,
            'platform_code' => $this->relationLoaded('platform') ? $this->platform?->code : null,
            'platform_name' => $this->relationLoaded('platform') ? $this->platform?->name : null,
            'store_id' => (int) $this->store_id,
            'store_name' => $this->relationLoaded('store') ? $this->store?->name : null,
            'credential_id' => $this->credential_id !== null ? (int) $this->credential_id : null,
            'credential_name' => $this->relationLoaded('credential') ? $this->credential?->name : null,
            'external_id' => $this->external_id,
            'name' => $this->name,
            'account_type' => $this->account_type,
            'brand' => $this->brand,
            'product_line' => $this->product_line,
            'owner_user_id' => $this->owner_user_id !== null ? (int) $this->owner_user_id : null,
            'owner_name' => $this->relationLoaded('owner') ? $this->owner?->name : null,
            'marketplace' => $this->marketplace,
            'currency' => $this->currency,
            'timezone' => $this->timezone,
            'status' => $this->status,
            'sync_status' => $this->sync_status,
            'last_synced_at' => $this->last_synced_at?->utc()->toIso8601ZuluString(),
            'extra_attributes' => $this->extra_attributes === null ? null : (object) $this->extra_attributes,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
