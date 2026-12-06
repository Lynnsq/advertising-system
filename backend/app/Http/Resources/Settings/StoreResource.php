<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Store
 */
class StoreResource extends JsonResource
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
            'code' => $this->code,
            'name' => $this->name,
            'marketplace' => $this->marketplace,
            'seller_type' => $this->seller_type,
            'seller_id' => $this->seller_id,
            'currency' => $this->currency,
            'timezone' => $this->timezone,
            'status' => $this->status,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
