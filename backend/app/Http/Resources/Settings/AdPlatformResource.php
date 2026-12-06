<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Models\AdPlatform;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdPlatform
 */
class AdPlatformResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'is_enabled' => (bool) $this->is_enabled,
            'capabilities' => $this->capabilities === null ? null : (object) $this->capabilities,
            'adapter_class' => $this->adapter_class,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
