<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\UpdatePreferencesRequest;
use App\Http\Resources\Admin\TenantResource;
use App\Http\Resources\Auth\UserProfileResource;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        /** @var User|null $user */
        $user = User::query()->where('email', $validated['email'])->first();

        if (! $user instanceof User || ! Hash::check($validated['password'], $user->password)) {
            if ($user instanceof User) {
                $this->auditLogger->log(
                    module: 'auth',
                    action: 'login_failed',
                    auditableType: User::class,
                    auditableId: $user->id,
                    after: ['email' => $validated['email']],
                    executionStatus: 'failed',
                    errorMessage: 'Invalid email or password',
                    tenantId: $user->is_platform_admin ? null : ($user->tenant_id !== null ? (int) $user->tenant_id : null),
                    actor: $user,
                );
            }

            return ApiResponse::error(ApiResponse::CODE_UNAUTHENTICATED, 'Invalid email or password', 401);
        }

        if ($user->status !== 'active') {
            $this->auditLogger->log(
                module: 'auth',
                action: 'login_failed',
                auditableType: User::class,
                auditableId: $user->id,
                after: ['email' => $user->email, 'status' => $user->status],
                executionStatus: 'failed',
                errorMessage: 'User account is inactive',
                tenantId: $user->is_platform_admin ? null : ($user->tenant_id !== null ? (int) $user->tenant_id : null),
                actor: $user,
            );

            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'User account is inactive', 403);
        }

        $tenant = null;
        if (! $user->is_platform_admin) {
            $tenant = $user->tenant_id !== null ? Tenant::query()->find((int) $user->tenant_id) : null;

            if (! $tenant instanceof Tenant || $tenant->status !== 'active') {
                $this->auditLogger->log(
                    module: 'auth',
                    action: 'login_failed',
                    auditableType: User::class,
                    auditableId: $user->id,
                    after: ['email' => $user->email, 'tenant_id' => $user->tenant_id],
                    executionStatus: 'failed',
                    errorMessage: 'Tenant is inactive or unavailable',
                    tenantId: $user->tenant_id !== null ? (int) $user->tenant_id : null,
                    actor: $user,
                );

                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Tenant is inactive or unavailable', 403);
            }
        }

        $now = Carbon::now('UTC');
        $user->forceFill(['last_login_at' => $now])->save();

        $tokenName = isset($validated['device_name']) && is_string($validated['device_name']) && $validated['device_name'] !== ''
            ? $validated['device_name']
            : 'api-token';
        $plainTextToken = $user->createToken($tokenName)->plainTextToken;

        $sessionPayload = $this->tenantContext->runWithoutTenantScope(function () use ($user, $tenant): array {
            if ($tenant instanceof Tenant) {
                $this->tenantContext->setTenant($tenant);
            } else {
                $this->tenantContext->enterPlatformScope();
            }

            return $this->buildSessionPayload($user);
        });

        $this->auditLogger->log(
            module: 'auth',
            action: 'login',
            auditableType: User::class,
            auditableId: $user->id,
            after: [
                'email' => $user->email,
                'last_login_at' => $now->toIso8601ZuluString(),
            ],
            tenantId: $user->is_platform_admin ? null : (int) $user->tenant_id,
            actor: $user,
        );

        return ApiResponse::success([
            'token' => $plainTextToken,
            'token_type' => 'Bearer',
            ...$sessionPayload,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->auditLogger->log(
            module: 'auth',
            action: 'logout',
            auditableType: User::class,
            auditableId: $user->id,
            after: ['email' => $user->email],
            actor: $user,
        );

        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return ApiResponse::success(null, 'ok');
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success($this->buildSessionPayload($user));
    }

    public function updatePreferences(UpdatePreferencesRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $before = [
            'locale' => $user->locale,
            'theme' => $user->theme,
            'timezone' => $user->timezone,
        ];

        $this->tenantContext->runWithoutTenantScope(function () use ($user, $validated): void {
            $user->fill($validated);
            $user->save();
            $user->load('department');
        });

        $after = [
            'locale' => $user->locale,
            'theme' => $user->theme,
            'timezone' => $user->timezone,
        ];

        $this->auditLogger->log(
            module: 'auth',
            action: 'update_preferences',
            auditableType: User::class,
            auditableId: $user->id,
            before: $before,
            after: $after,
            actor: $user,
        );

        return ApiResponse::success([
            'user' => (new UserProfileResource($user))->resolve(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSessionPayload(User $user): array
    {
        $this->tenantContext->runWithoutTenantScope(static function () use ($user): void {
            $user->loadMissing('department');
        });

        $activeTenant = $this->tenantContext->tenant();
        if (! $activeTenant instanceof Tenant && ! $user->is_platform_admin && $user->tenant_id !== null) {
            $activeTenant = Tenant::query()->find((int) $user->tenant_id);
        }

        if ($user->is_platform_admin) {
            $availableTenants = Tenant::query()
                ->orderBy('id')
                ->get()
                ->map(static fn (Tenant $tenant): array => (new TenantResource($tenant))->resolve())
                ->values()
                ->all();

            $roles = ['platform_admin'];
            $permissions = Permission::query()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->pluck('name')
                ->values()
                ->all();

            $menus = $this->buildMenuTree([], isPlatformAdmin: true);
            $dataScope = $this->dataScopeResolver
                ->resolveForUser($user, $activeTenant?->id !== null ? (int) $activeTenant->id : null)
                ->toArray();
        } else {
            $availableTenants = $activeTenant instanceof Tenant
                ? [(new TenantResource($activeTenant))->resolve()]
                : [];

            $tenantId = $activeTenant instanceof Tenant ? (int) $activeTenant->id : ($user->tenant_id !== null ? (int) $user->tenant_id : null);

            if ($tenantId !== null) {
                [$roles, $permissions, $permittedMenuIds, $dataScope] = $this->tenantContext->runInTenant(
                    $tenantId,
                    function () use ($user, $tenantId): array {
                        $user->unsetRelation('roles');
                        $user->unsetRelation('permissions');

                        $userRoles = $user->getRoleNames()->values()->all();
                        $allPermitted = $user->getAllPermissions();
                        $userPermissions = $allPermitted->pluck('name')->values()->all();
                        $menuIds = $allPermitted
                            ->where('type', 'menu')
                            ->pluck('id')
                            ->map(static fn (mixed $id): int => (int) $id)
                            ->values()
                            ->all();
                        $resolvedScope = $this->dataScopeResolver->resolveForUser($user, $tenantId)->toArray();

                        return [$userRoles, $userPermissions, $menuIds, $resolvedScope];
                    },
                );

                $menus = $this->buildMenuTree($permittedMenuIds, isPlatformAdmin: false);
            } else {
                $roles = [];
                $permissions = [];
                $menus = [];
                $dataScope = $this->dataScopeResolver->resolveForUser($user, null)->toArray();
            }
        }

        $profile = (new UserProfileResource($user))->resolve();
        $profile['roles'] = $roles;

        return [
            'user' => $profile,
            'active_tenant' => $activeTenant instanceof Tenant ? (new TenantResource($activeTenant))->resolve() : null,
            'available_tenants' => $availableTenants,
            'roles' => $roles,
            'permissions' => $permissions,
            'menus' => $menus,
            'data_scope' => $dataScope,
        ];
    }

    /**
     * @param  list<int>  $permittedMenuIds
     * @return list<array<string, mixed>>
     */
    private function buildMenuTree(array $permittedMenuIds, bool $isPlatformAdmin): array
    {
        /** @var Collection<int, Permission> $allMenus */
        $allMenus = Permission::query()
            ->where('type', 'menu')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $this->buildMenuNodes($allMenus, null, $permittedMenuIds, $isPlatformAdmin);
    }

    /**
     * @param  Collection<int, Permission>  $allMenus
     * @param  list<int>  $permittedMenuIds
     * @return list<array<string, mixed>>
     */
    private function buildMenuNodes(
        Collection $allMenus,
        ?int $parentId,
        array $permittedMenuIds,
        bool $isPlatformAdmin,
    ): array {
        $nodes = [];

        foreach ($allMenus->where('parent_id', $parentId) as $permission) {
            $children = $this->buildMenuNodes($allMenus, (int) $permission->id, $permittedMenuIds, $isPlatformAdmin);
            $isDirectlyPermitted = $isPlatformAdmin || in_array((int) $permission->id, $permittedMenuIds, true);
            $isContainer = $permission->component === null || $permission->component === '';

            if ($children === [] && ($isContainer || ! $isDirectlyPermitted)) {
                continue;
            }

            $node = [
                'id' => (int) $permission->id,
                'name' => $permission->name,
                'route_path' => $permission->route_path,
                'component' => $permission->component,
                'icon' => $permission->icon,
                'sort_order' => (int) $permission->sort_order,
                'i18n_key' => $permission->i18n_key,
            ];

            if ($children !== []) {
                $node['children'] = $children;
            }

            $nodes[] = $node;
        }

        return $nodes;
    }
}
