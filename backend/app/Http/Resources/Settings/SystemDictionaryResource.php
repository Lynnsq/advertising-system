<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Models\SystemDictionary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SystemDictionary
 */
class SystemDictionaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'tenant_id' => $this->tenant_id !== null ? (int) $this->tenant_id : null,
            'group_code' => $this->group_code,
            'item_key' => $this->item_key,
            'label_zh' => $this->label_zh,
            'label_en' => $this->label_en,
            'sort_order' => (int) $this->sort_order,
            'is_active' => (bool) $this->is_active,
            'extra' => $this->extra === null ? null : (object) $this->extra,
            'is_global' => $this->tenant_id === null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
