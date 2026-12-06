<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Iam;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Iam\StoreUserRequest;
use App\Http\Requests\Iam\UpdateUserRequest;
use App\Http\Resources\Iam\UserResource;
use App\Models\DataPermissionScope;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class UserController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();

        $paginator = $this->tenantContext->runInTenant($tenantId, function () use ($request, $tenantId): mixed {
            $query = User::query()->with(['department:id,name', 'roles']);

            $keyword = $request->query('keyword');
            if (is_string($keyword) && trim($keyword) !== '') {
                $term = '%'.trim($keyword).'%';
                $query->where(static function ($sub) use ($term): void {
                    $sub->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term);
                });
            }

            $status = $request->query('status');
            if (is_string($status) && trim($status) !== '') {
                $query->where('status', trim($status));
            }

            $departmentId = $request->query('department_id');
            if (is_numeric($departmentId) && (int) $departmentId > 0) {
                $query->where('department_id', (int) $departmentId);
            }

            $roleId = $request->query('role_id');
            if (is_numeric($roleId) && (int) $roleId > 0) {
                $targetRoleId = (int) $roleId;
                $query->whereHas('roles', static function ($roleQuery) use ($targetRoleId, $tenantId): void {
                    $roleQuery->where('roles.id', $targetRoleId)
                        ->where('roles.tenant_id', $tenantId);
                });
            }

            $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));

            return $query->orderBy('id')->paginate($perPage);
        });

        return ApiResponse::success([
            'items' => UserResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $tenant = $this->tenantContext->tenant();
        $validated = $request->validated();

        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
        if ($departmentId !== null && ! Department::query()->whereKey($departmentId)->exists()) {
            throw ValidationException::withMessages([
                'department_id' => ['Selected department does not exist in current tenant.'],
            ]);
        }

        $hasRoleAssignment = array_key_exists('role_ids', $validated) || array_key_exists('roles', $validated);
        $resolvedRoles = $hasRoleAssignment
            ? $this->resolveTenantRoles($tenantId, $validated)
            : collect();

        /** @var User $user */
        $user = DB::transaction(function () use ($tenantId, $tenant, $validated, $departmentId, $hasRoleAssignment, $resolvedRoles): User {
            /** @var User $created */
            $created = User::query()->create([
                'tenant_id' => $tenantId,
                'department_id' => $departmentId,
                'name' => trim((string) $validated['name']),
                'email' => trim((string) $validated['email']),
                'password' => $validated['password'],
                'is_platform_admin' => false,
                'status' => $validated['status'] ?? 'active',
                'locale' => $validated['locale'] ?? 'zh-CN',
                'theme' => $validated['theme'] ?? 'light',
                'timezone' => $validated['timezone'] ?? ($tenant?->default_timezone ?? 'America/Los_Angeles'),
            ]);

            $this->tenantContext->runInTenant($tenantId, function () use ($created, $hasRoleAssignment, $resolvedRoles): void {
                if ($hasRoleAssignment) {
                    $created->syncRoles($resolvedRoles);
                }

                app(PermissionRegistrar::class)->forgetCachedPermissions();
                $created->load(['department:id,name', 'roles']);
            });

            return $created;
        });

        $this->auditLogger->log(
            module: 'iam',
            action: 'create_user',
            auditableType: User::class,
            auditableId: $user->id,
            after: [
                ...$user->toArray(),
                'roles' => $user->roles->pluck('name')->values()->all(),
            ],
        );

        return ApiResponse::success((new UserResource($user))->resolve(), 'ok', 201);
    }

    public function show(int|string $user): JsonResponse
    {
        $record = $this->findTenantUser($user);

        if (! $record instanceof User) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'User not found', 404);
        }

        $tenantId = (int) $this->tenantContext->tenantId();
        $this->tenantContext->runInTenant($tenantId, static function () use ($record): void {
            $record->load(['department:id,name', 'roles']);
        });

        return ApiResponse::success((new UserResource($record))->resolve());
    }

    public function update(UpdateUserRequest $request, int|string $user): JsonResponse
    {
        $record = $this->findTenantUser($user);

        if (! $record instanceof User) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'User not found', 404);
        }

        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $this->tenantContext->runInTenant($tenantId, static function () use ($record): void {
            $record->load(['department:id,name', 'roles']);
        });

        $before = [
            ...$record->toArray(),
            'roles' => $record->roles->pluck('name')->values()->all(),
        ];

        if (array_key_exists('department_id', $validated) && $validated['department_id'] !== null) {
            $departmentId = (int) $validated['department_id'];
            if (! Department::query()->whereKey($departmentId)->exists()) {
                throw ValidationException::withMessages([
                    'department_id' => ['Selected department does not exist in current tenant.'],
                ]);
            }
            $validated['department_id'] = $departmentId;
        }

        $hasRoleAssignment = array_key_exists('role_ids', $validated) || array_key_exists('roles', $validated);
        $resolvedRoles = $hasRoleAssignment
            ? $this->resolveTenantRoles($tenantId, $validated)
            : collect();

        $attributes = [];
        foreach (['name', 'email', 'department_id', 'status', 'locale', 'theme', 'timezone'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = is_string($validated[$field])
                    ? trim($validated[$field])
                    : $validated[$field];
            }
        }

        if (isset($validated['password']) && is_string($validated['password']) && $validated['password'] !== '') {
            $attributes['password'] = $validated['password'];
        }

        /** @var User $freshUser */
        $freshUser = DB::transaction(function () use ($record, $tenantId, $attributes, $hasRoleAssignment, $resolvedRoles): User {
            if ($attributes !== []) {
                $record->update($attributes);
            }

            return $this->tenantContext->runInTenant($tenantId, function () use ($record, $hasRoleAssignment, $resolvedRoles): User {
                if ($hasRoleAssignment) {
                    $record->syncRoles($resolvedRoles);
                    app(PermissionRegistrar::class)->forgetCachedPermissions();
                }

                $record->unsetRelation('roles');
                $record->unsetRelation('permissions');

                return $record->fresh(['department:id,name', 'roles']) ?? $record;
            });
        });

        $this->auditLogger->log(
            module: 'iam',
            action: 'update_user',
            auditableType: User::class,
            auditableId: $freshUser->id,
            before: $before,
            after: [
                ...$freshUser->toArray(),
                'roles' => $freshUser->roles->pluck('name')->values()->all(),
            ],
        );

        return ApiResponse::success((new UserResource($freshUser))->resolve());
    }

    public function destroy(Request $request, int|string $user): JsonResponse
    {
        $record = $this->findTenantUser($user);

        if (! $record instanceof User) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'User not found', 404);
        }

        /** @var User|null $actor */
        $actor = $request->user();
        if ($actor instanceof User && (int) $record->id === (int) $actor->id) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Cannot delete your own account',
                409,
            );
        }

        $tenantId = (int) $this->tenantContext->tenantId();
        $this->tenantContext->runInTenant($tenantId, static function () use ($record): void {
            $record->load('roles');
        });

        $before = [
            ...$record->toArray(),
            'roles' => $record->roles->pluck('name')->values()->all(),
        ];
        $targetUserId = (int) $record->id;

        DB::transaction(static function () use ($record, $targetUserId): void {
            $record->tokens()->delete();

            DataPermissionScope::query()
                ->where('subject_type', 'user')
                ->where('subject_id', $targetUserId)
                ->delete();

            $record->delete();
        });

        $this->auditLogger->log(
            module: 'iam',
            action: 'delete_user',
            auditableType: User::class,
            auditableId: $targetUserId,
            before: $before,
        );

        return ApiResponse::success(null, 'ok');
    }

    private function findTenantUser(int|string $user): ?User
    {
        $idStr = (string) $user;
        if (! ctype_digit($idStr) || (int) $idStr <= 0) {
            return null;
        }

        return User::query()->find((int) $idStr);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return Collection<int, Role>
     */
    private function resolveTenantRoles(int $tenantId, array $validated): Collection
    {
        $resolved = collect();

        if (isset($validated['role_ids']) && is_array($validated['role_ids']) && $validated['role_ids'] !== []) {
            $roleIds = array_values(array_unique(array_map(
                static fn (mixed $id): int => (int) $id,
                $validated['role_ids'],
            )));

            $rolesById = Role::query()
                ->where('tenant_id', $tenantId)
                ->where('guard_name', 'web')
                ->whereIn('id', $roleIds)
                ->get();

            if ($rolesById->count() !== count($roleIds)) {
                throw ValidationException::withMessages([
                    'role_ids' => ['One or more selected roles do not belong to current tenant.'],
                ]);
            }

            $resolved = $resolved->merge($rolesById);
        }

        if (isset($validated['roles']) && is_array($validated['roles']) && $validated['roles'] !== []) {
            $roleNames = array_values(array_unique(array_map(
                static fn (mixed $name): string => trim((string) $name),
                $validated['roles'],
            )));

            $rolesByName = Role::query()
                ->where('tenant_id', $tenantId)
                ->where('guard_name', 'web')
                ->whereIn('name', $roleNames)
                ->get();

            if ($rolesByName->count() !== count($roleNames)) {
                throw ValidationException::withMessages([
                    'roles' => ['One or more selected roles do not belong to current tenant.'],
                ]);
            }

            $resolved = $resolved->merge($rolesByName);
        }

        return $resolved->unique('id')->values();
    }
}
