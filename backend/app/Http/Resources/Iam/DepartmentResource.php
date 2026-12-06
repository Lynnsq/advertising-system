<?php

declare(strict_types=1);

namespace App\Http\Resources\Iam;

use App\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Department
 */
class DepartmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $usersCount = $this->resource->getAttribute('users_count');

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'parent_id' => $this->parent_id !== null ? (int) $this->parent_id : null,
            'name' => $this->name,
            'leader_user_id' => $this->leader_user_id !== null ? (int) $this->leader_user_id : null,
            'leader_name' => $this->relationLoaded('leader') ? $this->leader?->name : null,
            'sort_order' => (int) $this->sort_order,
            'users_count' => $usersCount !== null
                ? (int) $usersCount
                : ($this->relationLoaded('users') ? $this->users->count() : 0),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
