<?php

declare(strict_types=1);

namespace App\Http\Resources\Iam;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $permissions = $this->relationLoaded('permissions')
            ? $this->permissions
                ->pluck('name')
                ->map(static fn (mixed $name): string => (string) $name)
                ->values()
                ->all()
            : [];

        $permissionIds = $this->relationLoaded('permissions')
            ? $this->permissions
                ->map(static fn (Permission $permission): int => (int) $permission->id)
                ->values()
                ->all()
            : [];

        $usersCount = $this->resource->getAttribute('users_count');

        return [
            'id' => (int) $this->id,
            'tenant_id' => $this->tenant_id !== null ? (int) $this->tenant_id : null,
            'name' => $this->name,
            'display_name' => $this->display_name,
            'description' => $this->description,
            'is_system' => (bool) $this->is_system,
            'permissions' => $permissions,
            'permission_ids' => $permissionIds,
            'users_count' => $usersCount !== null ? (int) $usersCount : 0,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
