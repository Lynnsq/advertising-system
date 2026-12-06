<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Models\PlatformCredential;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PlatformCredential
 */
class CredentialResource extends JsonResource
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
            'name' => $this->name,
            'auth_type' => $this->auth_type,
            'masked_credentials' => (object) $this->maskedCredentials(),
            'status' => $this->status,
            'expires_at' => $this->expires_at?->utc()->toIso8601ZuluString(),
            'last_verified_at' => $this->last_verified_at?->utc()->toIso8601ZuluString(),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
