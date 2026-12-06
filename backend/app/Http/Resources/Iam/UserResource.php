<?php

declare(strict_types=1);

namespace App\Http\Resources\Iam;

use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $roles = $this->relationLoaded('roles')
            ? $this->roles
                ->map(static fn (Role $role): array => [
                    'id' => (int) $role->id,
                    'name' => $role->name,
                    'display_name' => $role->display_name,
                ])
                ->values()
                ->all()
            : [];

        $roleIds = array_map(
            static fn (array $role): int => (int) $role['id'],
            $roles,
        );

        return [
            'id' => (int) $this->id,
            'tenant_id' => $this->tenant_id !== null ? (int) $this->tenant_id : null,
            'department_id' => $this->department_id !== null ? (int) $this->department_id : null,
            'department_name' => $this->relationLoaded('department') ? $this->department?->name : null,
            'name' => $this->name,
            'email' => $this->email,
            'is_platform_admin' => (bool) $this->is_platform_admin,
            'status' => $this->status,
            'locale' => $this->locale,
            'theme' => $this->theme,
            'timezone' => $this->timezone,
            'last_login_at' => $this->last_login_at?->utc()->toIso8601ZuluString(),
            'roles' => $roles,
            'role_ids' => $roleIds,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
