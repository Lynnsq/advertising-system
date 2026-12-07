<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\Department;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class IamAndRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();
    }

    public function test_department_crud_circular_parent_rejection_and_delete_conflicts(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $novaDept = Department::withoutGlobalScope(TenantScope::class)->where('tenant_id', $nova->id)->firstOrFail();

        $token = $this->loginAndGetToken('admin@acme.test');

        // List flat & tree
        $index = $this->withToken($token)->getJson('/api/v1/iam/departments');
        $index->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK);
        $this->assertCount(4, (array) $index->json('data.items'));
        $this->assertCount(1, (array) $index->json('data.tree'));
        $this->assertCount(3, (array) $index->json('data.tree.0.children'));
        $this->assertSame('Acme Tenant Admin', $index->json('data.tree.0.leader_name'));

        // Cross-tenant department read returns 40401
        $this->withToken($token)
            ->getJson("/api/v1/iam/departments/{$novaDept->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Create parent and child departments
        $parentResp = $this->withToken($token)->postJson('/api/v1/iam/departments', [
            'name' => 'Creative Studio',
            'leader_user_id' => $acmeAdmin->id,
            'sort_order' => 30,
        ]);
        $parentResp->assertStatus(201)
            ->assertJsonPath('data.name', 'Creative Studio')
            ->assertJsonPath('data.tenant_id', $acme->id);
        $parentId = (int) $parentResp->json('data.id');

        $childResp = $this->withToken($token)->postJson('/api/v1/iam/departments', [
            'name' => 'Video Production',
            'parent_id' => $parentId,
            'sort_order' => 31,
        ]);
        $childResp->assertStatus(201);
        $childId = (int) $childResp->json('data.id');

        $grandchildResp = $this->withToken($token)->postJson('/api/v1/iam/departments', [
            'name' => 'Short Video Editing',
            'parent_id' => $childId,
            'sort_order' => 32,
        ]);
        $grandchildResp->assertStatus(201);
        $grandchildId = (int) $grandchildResp->json('data.id');

        // Reject self-parent & descendant-parent with 422
        $this->withToken($token)
            ->putJson("/api/v1/iam/departments/{$parentId}", [
                'parent_id' => $parentId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->withToken($token)
            ->putJson("/api/v1/iam/departments/{$parentId}", [
                'parent_id' => $grandchildId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Cannot delete department with children -> 40901
        $this->withToken($token)
            ->deleteJson("/api/v1/iam/departments/{$parentId}")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Cannot delete department with assigned users -> 40901
        $us3pDept = Department::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $acme->id)
            ->where('name', 'US 3P Growth Team')
            ->firstOrFail();
        $this->withToken($token)
            ->deleteJson("/api/v1/iam/departments/{$us3pDept->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Delete leaves from bottom up succeeds
        $this->withToken($token)
            ->deleteJson("/api/v1/iam/departments/{$grandchildId}")
            ->assertStatus(200);
        $this->withToken($token)
            ->deleteJson("/api/v1/iam/departments/{$childId}")
            ->assertStatus(200);
        $this->withToken($token)
            ->deleteJson("/api/v1/iam/departments/{$parentId}")
            ->assertStatus(200);
    }

    public function test_user_crud_team_role_assignment_self_delete_block_and_cross_tenant_isolation(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();
        $superAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'superadmin@adops.test')->firstOrFail();

        $acmeDept = Department::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $acme->id)
            ->where('name', 'US 3P Growth Team')
            ->firstOrFail();
        $novaDept = Department::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $nova->id)
            ->firstOrFail();

        $operatorRole = Role::query()->where('tenant_id', $acme->id)->where('name', 'ad_operator')->firstOrFail();
        $analystRole = Role::query()->where('tenant_id', $acme->id)->where('name', 'analyst')->firstOrFail();
        $novaRole = Role::query()->where('tenant_id', $nova->id)->where('name', 'ad_operator')->firstOrFail();

        $token = $this->loginAndGetToken('admin@acme.test');

        // Filter users by role_id and keyword
        $listResp = $this->withToken($token)->getJson("/api/v1/iam/users?role_id={$operatorRole->id}&keyword=operator");
        $listResp->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.email', 'operator@acme.test')
            ->assertJsonPath('data.items.0.department_name', 'US 3P Growth Team')
            ->assertJsonPath('data.items.0.role_ids.0', $operatorRole->id);

        // Cross-tenant department/role rejected on store
        $this->withToken($token)->postJson('/api/v1/iam/users', [
            'name' => 'Bad Dept User',
            'email' => 'baddept@acme.test',
            'password' => 'Password123!',
            'department_id' => $novaDept->id,
            'role_ids' => [$operatorRole->id],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->withToken($token)->postJson('/api/v1/iam/users', [
            'name' => 'Bad Role User',
            'email' => 'badrole@acme.test',
            'password' => 'Password123!',
            'department_id' => $acmeDept->id,
            'role_ids' => [$novaRole->id],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Create user with is_platform_admin attempt -> forced false
        $createResp = $this->withToken($token)->postJson('/api/v1/iam/users', [
            'name' => 'New Acme Specialist',
            'email' => 'specialist@acme.test',
            'password' => 'Password123!',
            'department_id' => $acmeDept->id,
            'role_ids' => [$operatorRole->id],
            'is_platform_admin' => true,
            'locale' => 'en-US',
        ]);
        $createResp->assertStatus(201)
            ->assertJsonPath('data.is_platform_admin', false)
            ->assertJsonPath('data.tenant_id', $acme->id)
            ->assertJsonPath('data.roles.0.name', 'ad_operator');
        $newUserId = (int) $createResp->json('data.id');

        // New user can login with assigned team role
        app('auth')->forgetGuards();
        $newUserLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'specialist@acme.test',
            'password' => 'Password123!',
        ]);
        $newUserLogin->assertStatus(200)
            ->assertJsonPath('data.roles', ['ad_operator']);
        $newUserToken = (string) $newUserLogin->json('data.token');

        // Update user without password (empty string) and switch role to analyst
        app('auth')->forgetGuards();
        $updateResp = $this->withToken($token)->putJson("/api/v1/iam/users/{$newUserId}", [
            'name' => 'Updated Acme Analyst',
            'email' => 'specialist@acme.test',
            'password' => '',
            'role_ids' => [$analystRole->id],
        ]);
        $updateResp->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated Acme Analyst')
            ->assertJsonPath('data.roles.0.name', 'analyst');

        // Password unchanged -> old password still works
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/auth/login', [
            'email' => 'specialist@acme.test',
            'password' => 'Password123!',
        ])->assertStatus(200);

        // Self-delete blocked -> 40901
        app('auth')->forgetGuards();
        $this->withToken($token)
            ->deleteJson("/api/v1/iam/users/{$acmeAdmin->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Cross-tenant and platform admin user lookup returns 40401
        $this->withToken($token)
            ->getJson("/api/v1/iam/users/{$novaAdmin->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        $this->withToken($token)
            ->getJson("/api/v1/iam/users/{$superAdmin->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Delete created user revokes Sanctum tokens
        $this->withToken($token)
            ->deleteJson("/api/v1/iam/users/{$newUserId}")
            ->assertStatus(200);

        app('auth')->forgetGuards();
        $this->withToken($newUserToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('code', ApiResponse::CODE_UNAUTHENTICATED);
    }

    public function test_role_crud_permission_tree_platform_permission_guard_and_middleware_enforcement(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $acmeAdminToken = $this->loginAndGetToken('admin@acme.test');

        // Permission tree
        $treeResp = $this->withToken($acmeAdminToken)->getJson('/api/v1/iam/permissions/tree');
        $treeResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK);
        $this->assertNotEmpty($treeResp->json('data.items'));
        $this->assertNotEmpty($treeResp->json('data.tree'));

        // Roles list with users_count
        $rolesResp = $this->withToken($acmeAdminToken)->getJson('/api/v1/iam/roles');
        $rolesResp->assertStatus(200);
        $this->assertCount(3, (array) $rolesResp->json('data.items'));

        // Reject assigning platform.tenants.* to tenant role
        $platformPerm = Permission::query()->where('name', 'platform.tenants.manage')->firstOrFail();
        $this->withToken($acmeAdminToken)->postJson('/api/v1/iam/roles', [
            'name' => 'illegal_platform_role',
            'display_name' => 'Illegal Role',
            'permission_ids' => [$platformPerm->id],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->withToken($acmeAdminToken)->postJson('/api/v1/iam/roles', [
            'name' => 'illegal_platform_role_by_name',
            'permissions' => ['platform.tenants.view'],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Create custom role
        $createRoleResp = $this->withToken($acmeAdminToken)->postJson('/api/v1/iam/roles', [
            'name' => 'campaign_reviewer',
            'display_name' => 'Campaign Reviewer',
            'description' => 'Reviews audit logs and stores',
            'permissions' => ['dashboard.view', 'iam', 'audit.logs.view', 'settings', 'settings.stores.view'],
        ]);
        $createRoleResp->assertStatus(201)
            ->assertJsonPath('data.name', 'campaign_reviewer')
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.users_count', 0);
        $customRoleId = (int) $createRoleResp->json('data.id');

        // Reject renaming system role -> 422
        $systemRole = Role::query()->where('tenant_id', $acme->id)->where('name', 'ad_operator')->firstOrFail();
        $this->withToken($acmeAdminToken)->putJson("/api/v1/iam/roles/{$systemRole->id}", [
            'name' => 'renamed_operator',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Reject deleting system role -> 40901
        $this->withToken($acmeAdminToken)
            ->deleteJson("/api/v1/iam/roles/{$systemRole->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Reject deleting custom role while assigned to a user -> 40901
        $analyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        app(TenantContext::class)->runInTenant((int) $acme->id, static function () use ($analyst, $customRoleId): void {
            $analyst->assignRole($customRoleId);
        });

        $this->withToken($acmeAdminToken)
            ->deleteJson("/api/v1/iam/roles/{$customRoleId}")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Remove assignment and delete custom role cleanly
        app(TenantContext::class)->runInTenant((int) $acme->id, static function () use ($analyst, $customRoleId): void {
            $analyst->removeRole($customRoleId);
        });
        $this->withToken($acmeAdminToken)
            ->deleteJson("/api/v1/iam/roles/{$customRoleId}")
            ->assertStatus(200);

        // Cross-tenant role access -> 40401
        $novaRole = Role::query()->where('tenant_id', $nova->id)->where('name', 'tenant_admin')->firstOrFail();
        $this->withToken($acmeAdminToken)
            ->getJson("/api/v1/iam/roles/{$novaRole->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Permission middleware enforcement for operator & analyst
        app('auth')->forgetGuards();
        $operatorToken = $this->loginAndGetToken('operator@acme.test');
        foreach ([
            ['GET', '/api/v1/iam/departments'],
            ['POST', '/api/v1/iam/departments'],
            ['GET', '/api/v1/iam/users'],
            ['POST', '/api/v1/iam/users'],
            ['GET', '/api/v1/iam/roles'],
            ['GET', '/api/v1/iam/permissions/tree'],
            ['GET', '/api/v1/iam/data-scopes'],
            ['PUT', '/api/v1/iam/data-scopes'],
            ['GET', '/api/v1/audit-logs'],
        ] as [$method, $uri]) {
            $this->withToken($operatorToken)
                ->json($method, $uri)
                ->assertStatus(403)
                ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        }

        app('auth')->forgetGuards();
        $analystToken = $this->loginAndGetToken('analyst@acme.test');
        $this->withToken($analystToken)->getJson('/api/v1/audit-logs')->assertStatus(200);
        $this->withToken($analystToken)->getJson('/api/v1/iam/users')->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->withToken($analystToken)->putJson('/api/v1/iam/data-scopes', [])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_data_scope_listing_and_upsert_with_tenant_boundary_validation(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();
        $acmeStore = Store::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('code', 'WM-US-1P-01')->firstOrFail();
        $novaStore = Store::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('code', 'NOVA-US-3P-01')->firstOrFail();
        $acmeAccount = AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1003')->firstOrFail();
        $acmeCmp1 = AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1006')->firstOrFail();
        $acmeCmp2 = AdCampaign::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'CMP-ACME-1007')->firstOrFail();
        $novaCmp = AdCampaign::withoutGlobalScopes()->where('tenant_id', $nova->id)->where('external_id', 'CMP-NOVA-2001')->firstOrFail();

        $token = $this->loginAndGetToken('admin@acme.test');

        $indexResp = $this->withToken($token)->getJson('/api/v1/iam/data-scopes');
        $indexResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK);
        $this->assertCount(4, (array) $indexResp->json('data.items'));
        $this->assertCount(3, (array) $indexResp->json('data.options.stores'));
        $this->assertCount(4, (array) $indexResp->json('data.options.ad_accounts'));
        $this->assertCount(3, (array) $indexResp->json('data.options.roles'));
        $this->assertCount(11, (array) $indexResp->json('data.options.campaigns'));
        $this->assertCount(11, (array) $indexResp->json('data.options.skus'));

        // Cross-tenant subject rejected with 422
        $this->withToken($token)->putJson('/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $novaAdmin->id,
            'scope_mode' => 'all',
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Cross-tenant store_id rejected with 422
        $this->withToken($token)->putJson('/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $acmeOperator->id,
            'scope_mode' => 'custom',
            'platform_ids' => [],
            'store_ids' => [$novaStore->id],
            'ad_account_ids' => [],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Cross-tenant campaign_id rejected with 422
        $this->withToken($token)->putJson('/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $acmeOperator->id,
            'scope_mode' => 'custom',
            'campaign_ids' => [$novaCmp->id],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Valid custom scope upsert
        $expectedCmpIds = [(int) $acmeCmp1->id, (int) $acmeCmp2->id];
        sort($expectedCmpIds);

        $customUpsert = $this->withToken($token)->putJson('/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $acmeOperator->id,
            'scope_mode' => 'custom',
            'platform_ids' => [$acmeStore->platform_id],
            'store_ids' => [$acmeStore->id],
            'ad_account_ids' => [$acmeAccount->id],
            'sku_list' => ['SKU-100', 'SKU-200'],
            'campaign_ids' => [$acmeCmp1->id, $acmeCmp2->id],
        ]);
        $customUpsert->assertStatus(200)
            ->assertJsonPath('data.subject_name', 'Acme 3P Operator')
            ->assertJsonPath('data.scope_mode', 'custom')
            ->assertJsonPath('data.store_ids', [$acmeStore->id])
            ->assertJsonPath('data.ad_account_ids', [$acmeAccount->id])
            ->assertJsonPath('data.sku_list', ['SKU-100', 'SKU-200'])
            ->assertJsonPath('data.campaign_ids', $expectedCmpIds);

        // Switch to 'all' clears custom arrays
        $allUpsert = $this->withToken($token)->putJson('/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $acmeOperator->id,
            'scope_mode' => 'all',
            'platform_ids' => [$acmeStore->platform_id],
            'store_ids' => [$acmeStore->id],
            'ad_account_ids' => [$acmeAccount->id],
        ]);
        $allUpsert->assertStatus(200)
            ->assertJsonPath('data.scope_mode', 'all')
            ->assertJsonPath('data.platform_ids', [])
            ->assertJsonPath('data.store_ids', [])
            ->assertJsonPath('data.ad_account_ids', []);

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $acme->id,
            'module' => 'iam',
            'action' => 'upsert_data_scope',
        ]);
    }

    private function loginAndGetToken(string $email): string
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'Password123!',
        ]);

        $response->assertStatus(200);

        return (string) $response->json('data.token');
    }
}
