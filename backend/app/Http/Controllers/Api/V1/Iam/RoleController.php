<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Iam;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Iam\StoreRoleRequest;
use App\Http\Requests\Iam\UpdateRoleRequest;
use App\Http\Resources\Iam\RoleResource;
use App\Models\DataPermissionScope;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class RoleController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();

        $query = Role::query()
            ->where('tenant_id', $tenantId)
            ->with('permissions:id,name');

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('name', 'like', $term)
                    ->orWhere('display_name', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy('id')->paginate($perPage);

        /** @var list<int> $roleIds */
        $roleIds = collect($paginator->items())
            ->map(static fn (mixed $role): int => (int) $role->id)
            ->values()
            ->all();

        $counts = $this->countUsersByRoleIds($tenantId, $roleIds);
        foreach ($paginator->items() as $role) {
            if ($role instanceof Role) {
                $role->setAttribute('users_count', $counts[(int) $role->id] ?? 0);
            }
        }

        return ApiResponse::success([
            'items' => RoleResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreRoleRequest $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $hasPermissions = array_key_exists('permission_ids', $validated) || array_key_exists('permissions', $validated);
        $resolvedPermissions = $hasPermissions
            ? $this->resolveAssignablePermissions($validated)
            : collect();

        /** @var Role $role */
        $role = DB::transaction(function () use ($tenantId, $validated, $hasPermissions, $resolvedPermissions): Role {
            return $this->tenantContext->runInTenant($tenantId, function () use ($tenantId, $validated, $hasPermissions, $resolvedPermissions): Role {
                /** @var Role $created */
                $created = Role::query()->create([
                    'tenant_id' => $tenantId,
                    'name' => trim((string) $validated['name']),
                    'guard_name' => 'web',
                    'display_name' => isset($validated['display_name']) ? trim((string) $validated['display_name']) : null,
                    'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
                    'is_system' => false,
                ]);

                if ($hasPermissions) {
                    $created->syncPermissions($resolvedPermissions);
                }

                app(PermissionRegistrar::class)->forgetCachedPermissions();
                $created->load('permissions:id,name');
                $created->setAttribute('users_count', 0);

                return $created;
            });
        });

        $this->auditLogger->log(
            module: 'iam',
            action: 'create_role',
            auditableType: Role::class,
            auditableId: $role->id,
            after: [
                ...$role->toArray(),
                'permissions' => $role->permissions->pluck('name')->values()->all(),
            ],
        );

        return ApiResponse::success((new RoleResource($role))->resolve(), 'ok', 201);
    }

    public function show(int|string $role): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $record = $this->findTenantRole($tenantId, $role);

        if (! $record instanceof Role) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Role not found', 404);
        }

        $record->load('permissions:id,name');
        $counts = $this->countUsersByRoleIds($tenantId, [(int) $record->id]);
        $record->setAttribute('users_count', $counts[(int) $record->id] ?? 0);

        return ApiResponse::success((new RoleResource($record))->resolve());
    }

    public function update(UpdateRoleRequest $request, int|string $role): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $record = $this->findTenantRole($tenantId, $role);

        if (! $record instanceof Role) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Role not found', 404);
        }

        $validated = $request->validated();

        if ($record->is_system && array_key_exists('name', $validated) && trim((string) $validated['name']) !== $record->name) {
            throw ValidationException::withMessages([
                'name' => ['System roles cannot be renamed.'],
            ]);
        }

        $record->load('permissions:id,name');
        $before = [
            ...$record->toArray(),
            'permissions' => $record->permissions->pluck('name')->values()->all(),
        ];

        $hasPermissions = array_key_exists('permission_ids', $validated) || array_key_exists('permissions', $validated);
        $resolvedPermissions = $hasPermissions
            ? $this->resolveAssignablePermissions($validated)
            : collect();

        $attributes = [];
        if (array_key_exists('name', $validated)) {
            $attributes['name'] = trim((string) $validated['name']);
        }
        if (array_key_exists('display_name', $validated)) {
            $attributes['display_name'] = $validated['display_name'] !== null
                ? trim((string) $validated['display_name'])
                : null;
        }
        if (array_key_exists('description', $validated)) {
            $attributes['description'] = $validated['description'] !== null
                ? trim((string) $validated['description'])
                : null;
        }

        /** @var Role $freshRole */
        $freshRole = DB::transaction(function () use ($record, $tenantId, $attributes, $hasPermissions, $resolvedPermissions): Role {
            return $this->tenantContext->runInTenant($tenantId, function () use ($record, $attributes, $hasPermissions, $resolvedPermissions): Role {
                if ($attributes !== []) {
                    $record->update($attributes);
                }

                if ($hasPermissions) {
                    $record->syncPermissions($resolvedPermissions);
                }

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                return $record->fresh(['permissions:id,name']) ?? $record;
            });
        });

        $counts = $this->countUsersByRoleIds($tenantId, [(int) $freshRole->id]);
        $freshRole->setAttribute('users_count', $counts[(int) $freshRole->id] ?? 0);

        $this->auditLogger->log(
            module: 'iam',
            action: 'update_role',
            auditableType: Role::class,
            auditableId: $freshRole->id,
            before: $before,
            after: [
                ...$freshRole->toArray(),
                'permissions' => $freshRole->permissions->pluck('name')->values()->all(),
            ],
        );

        return ApiResponse::success((new RoleResource($freshRole))->resolve());
    }

    public function destroy(int|string $role): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $record = $this->findTenantRole($tenantId, $role);

        if (! $record instanceof Role) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Role not found', 404);
        }

        if ($record->is_system) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'System roles cannot be deleted',
                409,
            );
        }

        $counts = $this->countUsersByRoleIds($tenantId, [(int) $record->id]);
        if (($counts[(int) $record->id] ?? 0) > 0) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Cannot delete role that is assigned to users',
                409,
            );
        }

        $record->load('permissions:id,name');
        $before = [
            ...$record->toArray(),
            'permissions' => $record->permissions->pluck('name')->values()->all(),
        ];
        $roleId = (int) $record->id;

        DB::transaction(function () use ($record, $tenantId, $roleId): void {
            $this->tenantContext->runInTenant($tenantId, static function () use ($record, $roleId): void {
                DataPermissionScope::query()
                    ->where('subject_type', 'role')
                    ->where('subject_id', $roleId)
                    ->delete();

                $record->delete();
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            });
        });

        $this->auditLogger->log(
            module: 'iam',
            action: 'delete_role',
            auditableType: Role::class,
            auditableId: $roleId,
            before: $before,
        );

        return ApiResponse::success(null, 'ok');
    }

    private function findTenantRole(int $tenantId, int|string $role): ?Role
    {
        $idStr = (string) $role;
        if (! ctype_digit($idStr) || (int) $idStr <= 0) {
            return null;
        }

        return Role::query()
            ->where('tenant_id', $tenantId)
            ->find((int) $idStr);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return Collection<int, Permission>
     */
    private function resolveAssignablePermissions(array $validated): Collection
    {
        $resolved = collect();

        if (isset($validated['permission_ids']) && is_array($validated['permission_ids']) && $validated['permission_ids'] !== []) {
            $permissionIds = array_values(array_unique(array_map(
                static fn (mixed $id): int => (int) $id,
                $validated['permission_ids'],
            )));

            $byId = Permission::query()
                ->where('guard_name', 'web')
                ->whereIn('id', $permissionIds)
                ->get();

            if ($byId->count() !== count($permissionIds)) {
                throw ValidationException::withMessages([
                    'permission_ids' => ['One or more specified permissions do not exist.'],
                ]);
            }

            $resolved = $resolved->merge($byId);
        }

        if (isset($validated['permissions']) && is_array($validated['permissions']) && $validated['permissions'] !== []) {
            $permissionNames = array_values(array_unique(array_map(
                static fn (mixed $name): string => trim((string) $name),
                $validated['permissions'],
            )));

            $byName = Permission::query()
                ->where('guard_name', 'web')
                ->whereIn('name', $permissionNames)
                ->get();

            if ($byName->count() !== count($permissionNames)) {
                throw ValidationException::withMessages([
                    'permissions' => ['One or more specified permissions do not exist.'],
                ]);
            }

            $resolved = $resolved->merge($byName);
        }

        $uniquePermissions = $resolved->unique('id')->values();

        $forbidden = $uniquePermissions->filter(
            static fn (Permission $permission): bool => str_starts_with($permission->name, 'platform.tenants.'),
        );

        if ($forbidden->isNotEmpty()) {
            $field = array_key_exists('permission_ids', $validated) && ! array_key_exists('permissions', $validated)
                ? 'permission_ids'
                : 'permissions';

            throw ValidationException::withMessages([
                $field => ['Platform tenant permissions cannot be assigned to tenant roles.'],
            ]);
        }

        return $uniquePermissions;
    }

    /**
     * @param  list<int>  $roleIds
     * @return array<int, int>
     */
    private function countUsersByRoleIds(int $tenantId, array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');

        $pivotTable = $tableNames['model_has_roles'] ?? 'model_has_roles';
        $rolePivotKey = $columnNames['role_pivot_key'] ?? 'role_id';
        $morphKey = $columnNames['model_morph_key'] ?? 'model_id';
        $teamKey = $columnNames['team_foreign_key'] ?? 'tenant_id';

        return DB::table($pivotTable)
            ->join('users', static function ($join) use ($pivotTable, $morphKey): void {
                $join->on('users.id', '=', "{$pivotTable}.{$morphKey}")
                    ->whereNull('users.deleted_at');
            })
            ->where("{$pivotTable}.model_type", (new User)->getMorphClass())
            ->where("{$pivotTable}.{$teamKey}", $tenantId)
            ->whereIn("{$pivotTable}.{$rolePivotKey}", $roleIds)
            ->selectRaw("{$pivotTable}.{$rolePivotKey} as role_id, COUNT(DISTINCT {$pivotTable}.{$morphKey}) as aggregate")
            ->groupBy("{$pivotTable}.{$rolePivotKey}")
            ->pluck('aggregate', 'role_id')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();
    }
}
