<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Tenancy\TenantContext;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuthAndTenancyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();
    }

    public function test_all_five_seeded_accounts_can_login_with_expected_menus_roles_permissions_and_data_scope(): void
    {
        // 1. Platform super admin
        $superLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'superadmin@adops.test',
            'password' => 'Password123!',
        ]);

        $superLogin->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.is_platform_admin', true)
            ->assertJsonPath('data.active_tenant', null)
            ->assertJsonPath('data.roles', ['platform_admin'])
            ->assertJsonPath('data.data_scope.mode', 'all')
            ->assertJsonPath('data.data_scope.source', 'platform_admin');

        $this->assertNotEmpty($superLogin->json('data.token'));
        $this->assertCount(2, (array) $superLogin->json('data.available_tenants'));
        $this->assertContains('platform.tenants.view', (array) $superLogin->json('data.permissions'));
        $this->assertContains('platform.tenants.manage', (array) $superLogin->json('data.permissions'));
        $this->assertContains('platform.tenants.view', $this->collectMenuNames((array) $superLogin->json('data.menus')));

        // 2. Acme Tenant Admin
        $acmeAdminLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@acme.test',
            'password' => 'Password123!',
        ]);

        $acmeAdminLogin->assertStatus(200)
            ->assertJsonPath('data.user.is_platform_admin', false)
            ->assertJsonPath('data.active_tenant.code', 'acme_global')
            ->assertJsonPath('data.roles', ['tenant_admin'])
            ->assertJsonPath('data.data_scope.mode', 'all')
            ->assertJsonPath('data.data_scope.source', 'role_department_default');

        $this->assertCount(1, (array) $acmeAdminLogin->json('data.available_tenants'));
        $this->assertContains('iam.users.manage', (array) $acmeAdminLogin->json('data.permissions'));
        $this->assertNotContains('platform.tenants.view', (array) $acmeAdminLogin->json('data.permissions'));
        $acmeAdminMenus = $this->collectMenuNames((array) $acmeAdminLogin->json('data.menus'));
        $this->assertContains('iam.users.view', $acmeAdminMenus);
        $this->assertNotContains('platform.tenants.view', $acmeAdminMenus);

        // 3. Acme 3P Operator (user_override data scope)
        $operatorLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'operator@acme.test',
            'password' => 'Password123!',
        ]);

        $operatorLogin->assertStatus(200)
            ->assertJsonPath('data.active_tenant.code', 'acme_global')
            ->assertJsonPath('data.roles', ['ad_operator'])
            ->assertJsonPath('data.data_scope.mode', 'custom')
            ->assertJsonPath('data.data_scope.source', 'user_override');

        $this->assertCount(1, (array) $operatorLogin->json('data.data_scope.store_ids'));
        $this->assertCount(1, (array) $operatorLogin->json('data.data_scope.ad_account_ids'));
        $operatorMenus = $this->collectMenuNames((array) $operatorLogin->json('data.menus'));
        $this->assertNotContains('iam.users.view', $operatorMenus);
        $this->assertContains('settings.ad_accounts.view', $operatorMenus);

        // 4. Acme Data Analyst (department custom data scope + audit logs access)
        $analystLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'analyst@acme.test',
            'password' => 'Password123!',
        ]);

        $analystLogin->assertStatus(200)
            ->assertJsonPath('data.active_tenant.code', 'acme_global')
            ->assertJsonPath('data.roles', ['analyst'])
            ->assertJsonPath('data.data_scope.mode', 'custom')
            ->assertJsonPath('data.data_scope.source', 'role_department_default');

        $this->assertCount(2, (array) $analystLogin->json('data.data_scope.store_ids'));
        $analystMenus = $this->collectMenuNames((array) $analystLogin->json('data.menus'));
        $this->assertContains('audit.logs.view', $analystMenus);
        $this->assertNotContains('iam.users.view', $analystMenus);

        // 5. Nova Tenant Admin
        $novaLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@nova.test',
            'password' => 'Password123!',
        ]);

        $novaLogin->assertStatus(200)
            ->assertJsonPath('data.active_tenant.code', 'nova_brands')
            ->assertJsonPath('data.roles', ['tenant_admin'])
            ->assertJsonPath('data.data_scope.mode', 'all');
    }

    public function test_invalid_password_inactive_user_and_inactive_tenant_are_rejected_and_audited(): void
    {
        $invalidResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@acme.test',
            'password' => 'WrongPassword123!',
        ]);

        $invalidResponse->assertStatus(401)
            ->assertJsonPath('code', ApiResponse::CODE_UNAUTHENTICATED);

        $failedAudit = AuditLog::withoutGlobalScopes()
            ->where('module', 'auth')
            ->where('action', 'login_failed')
            ->where('execution_status', 'failed')
            ->orderByDesc('id')
            ->first();
        $this->assertInstanceOf(AuditLog::class, $failedAudit);
        $this->assertSame('Invalid email or password', $failedAudit->error_message);

        // Inactive user
        $operator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $operator->forceFill(['status' => 'inactive'])->save();

        $inactiveUserResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'operator@acme.test',
            'password' => 'Password123!',
        ]);

        $inactiveUserResponse->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Inactive tenant
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();
        $nova->forceFill(['status' => 'inactive'])->save();

        $inactiveTenantResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@nova.test',
            'password' => 'Password123!',
        ]);

        $inactiveTenantResponse->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_logout_revokes_token_and_preferences_update_logs_audit_diff(): void
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@acme.test',
            'password' => 'Password123!',
        ]);
        $token = (string) $login->json('data.token');

        $prefResponse = $this->withToken($token)->patchJson('/api/v1/auth/preferences', [
            'locale' => 'en-US',
            'theme' => 'dark',
            'timezone' => 'Asia/Shanghai',
        ]);

        $prefResponse->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.user.locale', 'en-US')
            ->assertJsonPath('data.user.theme', 'dark')
            ->assertJsonPath('data.user.timezone', 'Asia/Shanghai');

        $prefAudit = AuditLog::withoutGlobalScopes()
            ->where('module', 'auth')
            ->where('action', 'update_preferences')
            ->orderByDesc('id')
            ->first();
        $this->assertInstanceOf(AuditLog::class, $prefAudit);
        $this->assertSame('zh-CN', $prefAudit->diff['locale']['before'] ?? null);
        $this->assertSame('en-US', $prefAudit->diff['locale']['after'] ?? null);
        $this->assertSame('dark', $prefAudit->diff['theme']['after'] ?? null);

        $logoutResponse = $this->withToken($token)->postJson('/api/v1/auth/logout');
        $logoutResponse->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'logout',
            'execution_status' => 'success',
        ]);

        app('auth')->forgetGuards();

        $afterLogout = $this->withToken($token)->getJson('/api/v1/auth/me');
        $afterLogout->assertStatus(401)
            ->assertJsonPath('code', ApiResponse::CODE_UNAUTHENTICATED);
    }

    public function test_cross_tenant_header_from_tenant_user_returns_40301(): void
    {
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@acme.test',
            'password' => 'Password123!',
        ]);
        $token = (string) $login->json('data.token');

        $meResponse = $this->withToken($token)
            ->withHeader('X-Tenant-Id', (string) $nova->id)
            ->getJson('/api/v1/auth/me');

        $meResponse->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $iamResponse = $this->withToken($token)
            ->withHeader('X-Tenant-Id', (string) $nova->id)
            ->getJson('/api/v1/iam/departments');

        $iamResponse->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_platform_super_admin_tenant_switching_and_spatie_team_context_isolation(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'superadmin@adops.test',
            'password' => 'Password123!',
        ]);
        $token = (string) $login->json('data.token');

        // Without X-Tenant-Id: platform scope
        $platformMe = $this->withToken($token)->getJson('/api/v1/auth/me');
        $platformMe->assertStatus(200)
            ->assertJsonPath('data.active_tenant', null)
            ->assertJsonPath('data.data_scope.source', 'platform_admin');

        $tenantsIndex = $this->withToken($token)->getJson('/api/v1/admin/tenants');
        $tenantsIndex->assertStatus(200);
        $this->assertCount(2, (array) $tenantsIndex->json('data.items'));

        // Tenant-required IAM route without X-Tenant-Id returns 40001
        $missingTenantIam = $this->withToken($token)->getJson('/api/v1/iam/departments');
        $missingTenantIam->assertStatus(400)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // With X-Tenant-Id = Acme
        $acmeDepts = $this->withToken($token)
            ->withHeader('X-Tenant-Id', (string) $acme->id)
            ->getJson('/api/v1/iam/departments');
        $acmeDepts->assertStatus(200)
            ->assertHeader('X-Tenant-Id', (string) $acme->id);
        $this->assertCount(4, (array) $acmeDepts->json('data.items'));

        // With X-Tenant-Id = Nova
        $novaDepts = $this->withToken($token)
            ->withHeader('X-Tenant-Id', (string) $nova->id)
            ->getJson('/api/v1/iam/departments');
        $novaDepts->assertStatus(200)
            ->assertHeader('X-Tenant-Id', (string) $nova->id);
        $this->assertCount(1, (array) $novaDepts->json('data.items'));
        $this->assertSame('Nova Ad Ops', $novaDepts->json('data.items.0.name'));

        // Invalid/nonexistent X-Tenant-Id -> 40401
        $nonexistentTenant = $this->withToken($token)
            ->withHeader('X-Tenant-Id', '999999')
            ->getJson('/api/v1/auth/me');
        $nonexistentTenant->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Verify Spatie team context isolation for Acme Admin across Acme vs Nova
        $acmeAdmin = User::withoutGlobalScope(TenantScope::class)
            ->where('email', 'admin@acme.test')
            ->firstOrFail();

        /** @var TenantContext $tenantContext */
        $tenantContext = app(TenantContext::class);

        $hasRoleInAcme = $tenantContext->runInTenant((int) $acme->id, static function () use ($acmeAdmin): bool {
            $acmeAdmin->unsetRelation('roles');
            $acmeAdmin->unsetRelation('permissions');

            return $acmeAdmin->hasRole('tenant_admin') && $acmeAdmin->hasPermissionTo('iam.users.manage');
        });

        $hasRoleInNova = $tenantContext->runInTenant((int) $nova->id, static function () use ($acmeAdmin): bool {
            $acmeAdmin->unsetRelation('roles');
            $acmeAdmin->unsetRelation('permissions');

            return $acmeAdmin->hasRole('tenant_admin') || $acmeAdmin->hasPermissionTo('iam.users.manage');
        });

        $this->assertTrue($hasRoleInAcme);
        $this->assertFalse($hasRoleInNova);
    }

    public function test_tenant_scope_fails_closed_when_enforced_with_null_tenant_id(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = app(TenantContext::class);
        $tenantContext->reset();
        $tenantContext->enforce(true);

        try {
            $this->assertSame(0, Department::query()->count());
            $this->assertSame(0, User::query()->count());
            $this->assertSame(0, Store::query()->count());
            $this->assertSame(0, AuditLog::query()->count());
        } finally {
            $tenantContext->reset();
        }

        $this->assertGreaterThan(0, Department::query()->count());
        $this->assertGreaterThan(0, User::query()->count());
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @return list<string>
     */
    private function collectMenuNames(array $nodes): array
    {
        $names = [];
        foreach ($nodes as $node) {
            if (isset($node['name']) && is_string($node['name'])) {
                $names[] = $node['name'];
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $names = [...$names, ...$this->collectMenuNames($node['children'])];
            }
        }

        return $names;
    }
}
