<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdPlatform;
use App\Models\AuditLog;
use App\Models\DataPermissionScope;
use App\Models\ExchangeRate;
use App\Models\PlatformCredential;
use App\Models\Role;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\SystemDictionary;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SettingsAndDataScopeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private AdPlatform $walmart;

    private AdPlatform $amazon;

    private User $superAdmin;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    /**
     * @var array<int, string>
     */
    private array $tokenCache = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $this->acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $this->nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();
        $this->walmart = AdPlatform::query()->where('code', 'walmart_connect')->firstOrFail();
        $this->amazon = AdPlatform::query()->where('code', 'amazon_ads')->firstOrFail();

        $this->superAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'superadmin@adops.test')->firstOrFail();
        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        $this->novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();
    }

    public function test_platforms_listing_and_platform_admin_update_guard(): void
    {
        $unauth = $this->getJson('/api/v1/settings/platforms');
        $unauth->assertStatus(401)->assertJsonPath('code', ApiResponse::CODE_UNAUTHENTICATED);

        $listResponse = $this->getJson('/api/v1/settings/platforms', $this->authHeaders($this->acmeOperator));
        $listResponse->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonCount(2, 'data.items');

        $codes = collect($listResponse->json('data.items'))->pluck('code')->all();
        $this->assertContains('walmart_connect', $codes);
        $this->assertContains('amazon_ads', $codes);

        // Non-platform-admin cannot toggle platforms
        $forbidden = $this->patchJson(
            '/api/v1/settings/platforms/'.$this->amazon->id,
            ['is_enabled' => true],
            $this->authHeaders($this->acmeAdmin),
        );
        $forbidden->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Platform admin succeeds (even when X-Tenant-Id is selected, audit log remains global)
        $updated = $this->patchJson(
            '/api/v1/settings/platforms/'.$this->amazon->id,
            ['is_enabled' => true, 'capabilities' => ['status' => 'beta', 'marketplaces' => ['US', 'CA']]],
            $this->authHeaders($this->superAdmin, $this->acme->id),
        );
        $updated->assertStatus(200)
            ->assertJsonPath('data.code', 'amazon_ads')
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonPath('data.capabilities.status', 'beta');

        $audit = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('module', 'settings')
            ->where('action', 'update_platform')
            ->where('auditable_id', $this->amazon->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertNull($audit->tenant_id);
        $this->assertSame(false, $audit->diff['is_enabled']['before'] ?? null);
        $this->assertSame(true, $audit->diff['is_enabled']['after'] ?? null);
    }

    public function test_tenant_required_and_cross_tenant_header_guards(): void
    {
        // Platform admin without X-Tenant-Id gets 400 on tenant-required endpoint
        $missingTenant = $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->superAdmin));
        $missingTenant->assertStatus(400)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Regular user cannot spoof another tenant's X-Tenant-Id
        $crossTenant = $this->getJson(
            '/api/v1/settings/stores',
            $this->authHeaders($this->acmeAdmin, $this->nova->id),
        );
        $crossTenant->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_ad_data_scope_enforcement_for_admin_operator_and_analyst(): void
    {
        $wmUs3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-3P-01')->firstOrFail();
        $wmUs1p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-1P-01')->firstOrFail();
        $wmCa3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-CA-3P-01')->firstOrFail();
        $novaStore = Store::withoutGlobalScopes()->where('tenant_id', $this->nova->id)->where('code', 'NOVA-US-3P-01')->firstOrFail();

        $acc1001 = AdAccount::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $acc1002 = AdAccount::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('external_id', 'WM-ACC-1002')->firstOrFail();
        $acc1004 = AdAccount::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('external_id', 'WM-ACC-1004')->firstOrFail();
        $novaAcc = AdAccount::withoutGlobalScopes()->where('tenant_id', $this->nova->id)->where('external_id', 'NOVA-ACC-2001')->firstOrFail();

        // 1. admin@acme.test (all) sees 3 Acme stores and 4 Acme accounts, never Nova
        $adminStores = $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->acmeAdmin));
        $adminStores->assertStatus(200)
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.pagination.total', 3);
        $this->assertNotContains('NOVA-US-3P-01', collect($adminStores->json('data.items'))->pluck('code')->all());

        $adminAccounts = $this->getJson('/api/v1/settings/ad-accounts', $this->authHeaders($this->acmeAdmin));
        $adminAccounts->assertStatus(200)
            ->assertJsonCount(4, 'data.items')
            ->assertJsonPath('data.pagination.total', 4);
        $this->assertNotContains('NOVA-ACC-2001', collect($adminAccounts->json('data.items'))->pluck('external_id')->all());

        // Filter checks for admin
        $filteredAccounts = $this->getJson(
            '/api/v1/settings/ad-accounts?marketplace=CA&brand=Acme%20Home',
            $this->authHeaders($this->acmeAdmin),
        );
        $filteredAccounts->assertStatus(200)->assertJsonCount(1, 'data.items');
        $this->assertSame('WM-ACC-1004', $filteredAccounts->json('data.items.0.external_id'));

        // 2. operator@acme.test (user_override: only WM-US-3P-01 & WM-ACC-1001)
        $opStores = $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->acmeOperator));
        $opStores->assertStatus(200)->assertJsonCount(1, 'data.items');
        $this->assertSame('WM-US-3P-01', $opStores->json('data.items.0.code'));

        $opAccounts = $this->getJson('/api/v1/settings/ad-accounts', $this->authHeaders($this->acmeOperator));
        $opAccounts->assertStatus(200)->assertJsonCount(1, 'data.items');
        $this->assertSame('WM-ACC-1001', $opAccounts->json('data.items.0.external_id'));

        // Allowed single-record reads
        $this->getJson('/api/v1/settings/stores/'.$wmUs3p->id, $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $this->getJson('/api/v1/settings/ad-accounts/'.$acc1001->id, $this->authHeaders($this->acmeOperator))->assertStatus(200);

        // Out-of-scope same-tenant records -> 40301
        $this->getJson('/api/v1/settings/ad-accounts/'.$acc1002->id, $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->getJson('/api/v1/settings/stores/'.$wmUs1p->id, $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Cross-tenant records -> 40401 (never 403)
        $this->getJson('/api/v1/settings/ad-accounts/'.$novaAcc->id, $this->authHeaders($this->acmeOperator))
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        $this->getJson('/api/v1/settings/stores/'.$novaStore->id, $this->authHeaders($this->acmeOperator))
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Operator lacks manage permission -> 40301
        $this->postJson('/api/v1/settings/stores', [
            'platform_id' => $this->walmart->id,
            'code' => 'WM-DENIED',
            'name' => 'Denied Store',
            'marketplace' => 'US',
            'seller_type' => '3p_seller',
            'currency' => 'USD',
            'timezone' => 'America/Los_Angeles',
        ], $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // 3. analyst@acme.test (department default: WM-US-3P-01, WM-US-1P-01)
        $analystStores = $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->acmeAnalyst));
        $analystStores->assertStatus(200)->assertJsonCount(2, 'data.items');
        $analystStoreCodes = collect($analystStores->json('data.items'))->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['WM-US-3P-01', 'WM-US-1P-01'], $analystStoreCodes);

        $analystAccounts = $this->getJson('/api/v1/settings/ad-accounts', $this->authHeaders($this->acmeAnalyst));
        $analystAccounts->assertStatus(200)->assertJsonCount(3, 'data.items');
        $analystExtIds = collect($analystAccounts->json('data.items'))->pluck('external_id')->all();
        $this->assertEqualsCanonicalizing(['WM-ACC-1001', 'WM-ACC-1002', 'WM-ACC-1003'], $analystExtIds);
        $this->assertNotContains('WM-ACC-1004', $analystExtIds);

        $this->getJson('/api/v1/settings/stores/'.$wmCa3p->id, $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->getJson('/api/v1/settings/ad-accounts/'.$acc1004->id, $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Analyst cannot mutate
        $this->postJson('/api/v1/settings/ad-accounts', [
            'platform_id' => $this->walmart->id,
            'store_id' => $wmUs3p->id,
            'external_id' => 'WM-ACC-9999',
            'name' => 'Unauthorized',
            'account_type' => '3p_seller',
            'marketplace' => 'US',
            'currency' => 'USD',
            'timezone' => 'America/Los_Angeles',
        ], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_dynamic_data_scope_precedence_user_override_beats_role_and_union_applies_on_removal(): void
    {
        $operatorRole = Role::query()
            ->where('tenant_id', $this->acme->id)
            ->where('name', 'ad_operator')
            ->firstOrFail();

        $wmCa3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-CA-3P-01')->firstOrFail();

        // Add wider 'all' role scope for ad_operator
        DataPermissionScope::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            [
                'tenant_id' => $this->acme->id,
                'subject_type' => 'role',
                'subject_id' => $operatorRole->id,
            ],
            [
                'scope_mode' => 'all',
                'platform_ids' => null,
                'store_ids' => null,
                'ad_account_ids' => null,
            ],
        );

        // User override MUST still restrict operator@acme.test to 1 store and 1 account
        $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->acmeOperator))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/settings/ad-accounts', $this->authHeaders($this->acmeOperator))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items');

        // Replace role scope with custom CA store, and verify user override still wins
        DataPermissionScope::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('subject_type', 'role')
            ->where('subject_id', $operatorRole->id)
            ->update([
                'scope_mode' => 'custom',
                'store_ids' => [$wmCa3p->id],
            ]);

        $stillRestricted = $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->acmeOperator));
        $stillRestricted->assertStatus(200)->assertJsonCount(1, 'data.items');
        $this->assertSame('WM-US-3P-01', $stillRestricted->json('data.items.0.code'));

        // Remove user_override -> role scope now takes effect (CA store + CA account)
        DataPermissionScope::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('subject_type', 'user')
            ->where('subject_id', $this->acmeOperator->id)
            ->delete();

        $afterRemovalStores = $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->acmeOperator));
        $afterRemovalStores->assertStatus(200)->assertJsonCount(1, 'data.items');
        $this->assertSame('WM-CA-3P-01', $afterRemovalStores->json('data.items.0.code'));

        $afterRemovalAccounts = $this->getJson('/api/v1/settings/ad-accounts', $this->authHeaders($this->acmeOperator));
        $afterRemovalAccounts->assertStatus(200)->assertJsonCount(1, 'data.items');
        $this->assertSame('WM-ACC-1004', $afterRemovalAccounts->json('data.items.0.external_id'));

        // Switch role scope back to 'all' -> operator now inherits 'all' (3 stores, 4 accounts)
        DataPermissionScope::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('subject_type', 'role')
            ->where('subject_id', $operatorRole->id)
            ->update([
                'scope_mode' => 'all',
                'store_ids' => null,
            ]);

        $this->getJson('/api/v1/settings/stores', $this->authHeaders($this->acmeOperator))
            ->assertStatus(200)
            ->assertJsonCount(3, 'data.items');
        $this->getJson('/api/v1/settings/ad-accounts', $this->authHeaders($this->acmeOperator))
            ->assertStatus(200)
            ->assertJsonCount(4, 'data.items');
    }

    public function test_store_and_ad_account_crud_conflict_and_scope_validation(): void
    {
        $wmUs3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-3P-01')->firstOrFail();
        $wmUs1p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-1P-01')->firstOrFail();
        $acc1003 = AdAccount::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('external_id', 'WM-ACC-1003')->firstOrFail();
        $novaStore = Store::withoutGlobalScopes()->where('tenant_id', $this->nova->id)->where('code', 'NOVA-US-3P-01')->firstOrFail();
        $novaCred = PlatformCredential::withoutGlobalScopes()->where('tenant_id', $this->nova->id)->firstOrFail();

        // Cannot delete a store that still has ad accounts
        $this->deleteJson('/api/v1/settings/stores/'.$wmUs3p->id, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Create, update, delete empty store
        $createStore = $this->postJson('/api/v1/settings/stores', [
            'platform_id' => $this->walmart->id,
            'code' => 'WM-MX-3P-01',
            'name' => 'Acme Walmart MX 3P',
            'marketplace' => 'mx',
            'seller_type' => '3p_seller',
            'seller_id' => 'WM-MX-9001',
            'currency' => 'mxn',
            'timezone' => 'America/Los_Angeles',
        ], $this->authHeaders($this->acmeAdmin));

        $createStore->assertStatus(201)
            ->assertJsonPath('data.code', 'WM-MX-3P-01')
            ->assertJsonPath('data.marketplace', 'MX')
            ->assertJsonPath('data.currency', 'MXN');

        $newStoreId = (int) $createStore->json('data.id');

        $this->putJson('/api/v1/settings/stores/'.$newStoreId, [
            'name' => 'Acme Walmart MX Updated',
            'status' => 'inactive',
        ], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Acme Walmart MX Updated')
            ->assertJsonPath('data.status', 'inactive');

        $this->deleteJson('/api/v1/settings/stores/'.$newStoreId, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200);

        // Cross-tenant foreign references in AdAccount create return 422
        $this->postJson('/api/v1/settings/ad-accounts', [
            'platform_id' => $this->walmart->id,
            'store_id' => $novaStore->id,
            'credential_id' => $novaCred->id,
            'owner_user_id' => $this->novaAdmin->id,
            'external_id' => 'WM-ACC-CROSS',
            'name' => 'Cross Tenant Account',
            'account_type' => '3p_seller',
            'marketplace' => 'US',
            'currency' => 'USD',
            'timezone' => 'America/Los_Angeles',
        ], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // User WITH settings.ad_accounts.manage permission but restricted AdDataScope cannot create/edit under unauthorized store
        app(TenantContext::class)->runInTenant($this->acme->id, function (): void {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->acmeOperator->givePermissionTo('settings.ad_accounts.manage');
        });

        $this->postJson('/api/v1/settings/ad-accounts', [
            'platform_id' => $this->walmart->id,
            'store_id' => $wmUs1p->id,
            'external_id' => 'WM-ACC-UNAUTH-STORE',
            'name' => 'Out of Scope Store Account',
            'account_type' => '1p_supplier',
            'marketplace' => 'US',
            'currency' => 'USD',
            'timezone' => 'America/Los_Angeles',
        ], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->putJson('/api/v1/settings/ad-accounts/'.$acc1003->id, [
            'name' => 'Attempted Unauthorized Edit',
        ], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Allowed store creation + cleanup succeeds
        $allowedCreate = $this->postJson('/api/v1/settings/ad-accounts', [
            'platform_id' => $this->walmart->id,
            'store_id' => $wmUs3p->id,
            'external_id' => 'WM-ACC-SCOPED-OK',
            'name' => 'Scoped Account OK',
            'account_type' => '3p_seller',
            'brand' => 'Acme Home',
            'marketplace' => 'US',
            'currency' => 'USD',
            'timezone' => 'America/Los_Angeles',
        ], $this->authHeaders($this->acmeOperator));

        $allowedCreate->assertStatus(201)->assertJsonPath('data.external_id', 'WM-ACC-SCOPED-OK');
        $createdAccountId = (int) $allowedCreate->json('data.id');

        $this->deleteJson('/api/v1/settings/ad-accounts/'.$createdAccountId, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200);
    }

    public function test_credentials_encryption_masking_preservation_conflict_and_mock_connectivity(): void
    {
        $primaryCred = PlatformCredential::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('name', 'Acme Walmart Primary OAuth2')
            ->firstOrFail();

        $expiredCred = PlatformCredential::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('name', 'Acme Walmart Expired Test Credential')
            ->firstOrFail();

        $novaCred = PlatformCredential::withoutGlobalScopes()
            ->where('tenant_id', $this->nova->id)
            ->firstOrFail();

        // Listing never exposes raw secret or credentials_encrypted
        $listRes = $this->getJson('/api/v1/settings/credentials', $this->authHeaders($this->acmeAdmin));
        $listRes->assertStatus(200)->assertJsonCount(2, 'data.items');
        $rawJson = (string) $listRes->getContent();
        $this->assertStringNotContainsString('credentials_encrypted', $rawJson);
        $this->assertStringNotContainsString('wm_acme_secret_live_99887766', $rawJson);
        $this->assertStringNotContainsString('wm_acme_secret_invalid_002', $rawJson);

        // Cross-tenant credential -> 40401
        $this->getJson('/api/v1/settings/credentials/'.$novaCred->id, $this->authHeaders($this->acmeAdmin))
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Create new credential and verify encryption + masking
        $superSecret = 'wm_created_secret_value_12345678';
        $createRes = $this->postJson('/api/v1/settings/credentials', [
            'platform_id' => $this->walmart->id,
            'name' => 'Acme Test Invalid Active Credential',
            'auth_type' => 'oauth2',
            'credentials' => [
                'client_id' => 'wm_created_client_009',
                'client_secret' => $superSecret,
                'consumer_id' => 'acme-consumer-009',
            ],
            'status' => 'active',
        ], $this->authHeaders($this->acmeAdmin));

        $createRes->assertStatus(201)->assertJsonPath('data.name', 'Acme Test Invalid Active Credential');
        $this->assertStringNotContainsString($superSecret, (string) $createRes->getContent());
        $this->assertStringNotContainsString('credentials_encrypted', (string) $createRes->getContent());

        $createdId = (int) $createRes->json('data.id');
        $rawDbEncrypted = (string) DB::table('platform_credentials')->where('id', $createdId)->value('credentials_encrypted');
        $this->assertStringNotContainsString($superSecret, $rawDbEncrypted);

        // Update with masked placeholder preserves existing keys while rotating client_secret to an invalid-marked value
        $maskedClientId = (string) $createRes->json('data.masked_credentials.client_id');
        $this->assertStringContainsString('****', $maskedClientId);

        $rotatedSecret = 'wm_invalid_secret_99990000';
        $updateRes = $this->putJson('/api/v1/settings/credentials/'.$createdId, [
            'name' => 'Acme Rotated Credential',
            'credentials' => [
                'client_id' => $maskedClientId,
                'client_secret' => $rotatedSecret,
            ],
        ], $this->authHeaders($this->acmeAdmin));

        $updateRes->assertStatus(200)->assertJsonPath('data.name', 'Acme Rotated Credential');
        $this->assertStringNotContainsString($rotatedSecret, (string) $updateRes->getContent());

        /** @var PlatformCredential $reloadedCreated */
        $reloadedCreated = PlatformCredential::withoutGlobalScopes()->findOrFail($createdId);
        $decrypted = $reloadedCreated->credentials_encrypted;
        $this->assertSame('wm_created_client_009', $decrypted['client_id'] ?? null);
        $this->assertSame('acme-consumer-009', $decrypted['consumer_id'] ?? null);
        $this->assertSame($rotatedSecret, $decrypted['client_secret'] ?? null);

        // Mock connectivity tests
        $testOk = $this->postJson('/api/v1/settings/credentials/'.$primaryCred->id.'/test', [], $this->authHeaders($this->acmeAdmin));
        $testOk->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.success', true)
            ->assertJsonPath('data.status', 'active');
        $this->assertIsInt($testOk->json('data.latency_ms'));

        $testExpired = $this->postJson('/api/v1/settings/credentials/'.$expiredCred->id.'/test', [], $this->authHeaders($this->acmeAdmin));
        $testExpired->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.status', 'expired');

        // Active credential with invalid secret flips to invalid on test
        $testInvalid = $this->postJson('/api/v1/settings/credentials/'.$createdId.'/test', [], $this->authHeaders($this->acmeAdmin));
        $testInvalid->assertStatus(200)
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.status', 'invalid');

        // Verify audit logs recorded both success and failed without exposing raw secrets
        $auditLogs = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('auditable_type', PlatformCredential::class)
            ->get();

        $this->assertTrue($auditLogs->where('action', 'test_credential')->where('execution_status', 'success')->isNotEmpty());
        $this->assertTrue($auditLogs->where('action', 'test_credential')->where('execution_status', 'failed')->isNotEmpty());

        $auditJson = $auditLogs->toJson();
        $this->assertStringNotContainsString('wm_acme_secret_live_99887766', $auditJson);
        $this->assertStringNotContainsString('wm_acme_secret_invalid_002', $auditJson);
        $this->assertStringNotContainsString($superSecret, $auditJson);
        $this->assertStringNotContainsString($rotatedSecret, $auditJson);

        // Referenced credential cannot be deleted -> 40901
        $this->deleteJson('/api/v1/settings/credentials/'.$primaryCred->id, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Unreferenced credential can be deleted
        $this->deleteJson('/api/v1/settings/credentials/'.$createdId, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200);
    }

    public function test_exchange_rates_and_dictionaries_tenant_overrides_and_global_protection(): void
    {
        $globalRate = ExchangeRate::query()
            ->whereNull('tenant_id')
            ->where('from_currency', 'USD')
            ->where('to_currency', 'CAD')
            ->firstOrFail();

        $novaRate = ExchangeRate::query()->create([
            'tenant_id' => $this->nova->id,
            'from_currency' => 'EUR',
            'to_currency' => 'USD',
            'rate' => '1.0800',
            'effective_date' => '2026-12-01',
        ]);

        // Acme sees global rates + its override
        $ratesRes = $this->getJson('/api/v1/settings/exchange-rates', $this->authHeaders($this->acmeAdmin));
        $ratesRes->assertStatus(200);
        $rateItems = collect($ratesRes->json('data.items'));
        $this->assertTrue($rateItems->contains(fn (array $item): bool => $item['tenant_id'] === $this->acme->id && $item['from_currency'] === 'CAD' && $item['rate'] === '0.7250'));
        $this->assertFalse($rateItems->contains(fn (array $item): bool => $item['id'] === $novaRate->id));

        // Tenant admin creates tenant override
        $upsertTenantRate = $this->putJson('/api/v1/settings/exchange-rates', [
            'from_currency' => 'usd',
            'to_currency' => 'cad',
            'rate' => 1.39,
            'effective_date' => '2026-12-02',
        ], $this->authHeaders($this->acmeAdmin));

        $upsertTenantRate->assertStatus(200)
            ->assertJsonPath('data.tenant_id', $this->acme->id)
            ->assertJsonPath('data.from_currency', 'USD')
            ->assertJsonPath('data.to_currency', 'CAD')
            ->assertJsonPath('data.rate', '1.3900')
            ->assertJsonPath('data.is_global', false);

        // Tenant admin cannot create global rate or delete global rate -> 40301
        $this->putJson('/api/v1/settings/exchange-rates', [
            'from_currency' => 'EUR',
            'to_currency' => 'USD',
            'rate' => 1.09,
            'effective_date' => '2026-12-02',
            'is_global' => true,
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->deleteJson('/api/v1/settings/exchange-rates/'.$globalRate->id, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Tenant admin gets 40401 on another tenant's rate
        $this->deleteJson('/api/v1/settings/exchange-rates/'.$novaRate->id, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Platform admin updates existing global rate cleanly without creating duplicate NULL rows
        $beforeGlobalCount = ExchangeRate::query()
            ->whereNull('tenant_id')
            ->where('from_currency', 'USD')
            ->where('to_currency', 'CAD')
            ->whereDate('effective_date', '2026-12-01')
            ->count();
        $this->assertSame(1, $beforeGlobalCount);

        $this->putJson('/api/v1/settings/exchange-rates', [
            'from_currency' => 'USD',
            'to_currency' => 'CAD',
            'rate' => '1.3910',
            'effective_date' => '2026-12-01',
        ], $this->authHeaders($this->superAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.id', $globalRate->id)
            ->assertJsonPath('data.rate', '1.3910')
            ->assertJsonPath('data.is_global', true);

        $afterGlobalCount = ExchangeRate::query()
            ->whereNull('tenant_id')
            ->where('from_currency', 'USD')
            ->where('to_currency', 'CAD')
            ->whereDate('effective_date', '2026-12-01')
            ->count();
        $this->assertSame(1, $afterGlobalCount);

        // Dictionaries
        $globalDict = SystemDictionary::query()->whereNull('tenant_id')->where('group_code', 'marketplace')->firstOrFail();
        $novaDict = SystemDictionary::query()->create([
            'tenant_id' => $this->nova->id,
            'group_code' => 'brand_tier',
            'item_key' => 'vip',
            'label_zh' => 'VIP 品牌',
            'label_en' => 'VIP Brand',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Filter by group_code
        $dictList = $this->getJson('/api/v1/settings/dictionaries?group_code=marketplace', $this->authHeaders($this->acmeAdmin));
        $dictList->assertStatus(200)->assertJsonCount(3, 'data.items');

        // Tenant creates/updates/deletes own dictionary
        $createDict = $this->postJson('/api/v1/settings/dictionaries', [
            'group_code' => 'brand_tier',
            'item_key' => 'core',
            'label_zh' => '核心品牌',
            'label_en' => 'Core Brand',
            'sort_order' => 10,
            'is_active' => true,
        ], $this->authHeaders($this->acmeAdmin));
        $createDict->assertStatus(201)->assertJsonPath('data.tenant_id', $this->acme->id)->assertJsonPath('data.is_global', false);
        $acmeDictId = (int) $createDict->json('data.id');

        $this->putJson('/api/v1/settings/dictionaries/'.$acmeDictId, [
            'label_en' => 'Core Brand Updated',
        ], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.label_en', 'Core Brand Updated');

        // Tenant cannot create/edit/delete global dictionary -> 40301
        $this->postJson('/api/v1/settings/dictionaries', [
            'group_code' => 'brand_tier',
            'item_key' => 'global_forbidden',
            'label_zh' => '全局',
            'label_en' => 'Global',
            'is_global' => true,
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->putJson('/api/v1/settings/dictionaries/'.$globalDict->id, [
            'label_en' => 'Hacked',
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->deleteJson('/api/v1/settings/dictionaries/'.$globalDict->id, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Tenant gets 40401 on Nova dictionary
        $this->putJson('/api/v1/settings/dictionaries/'.$novaDict->id, [
            'label_en' => 'Cross Tenant',
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Platform admin can create & delete a global dictionary item
        $globalCreated = $this->postJson('/api/v1/settings/dictionaries', [
            'group_code' => 'campaign_tag',
            'item_key' => 'holiday',
            'label_zh' => '大促标签',
            'label_en' => 'Holiday Promo',
        ], $this->authHeaders($this->superAdmin));
        $globalCreated->assertStatus(201)->assertJsonPath('data.is_global', true)->assertJsonPath('data.tenant_id', null);

        $this->deleteJson('/api/v1/settings/dictionaries/'.$globalCreated->json('data.id'), [], $this->authHeaders($this->superAdmin))
            ->assertStatus(200);
        $this->deleteJson('/api/v1/settings/dictionaries/'.$acmeDictId, [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200);
    }

    public function test_tenant_settings_masking_secret_preservation_and_audit_diff(): void
    {
        // Operator lacks settings.tenant.view -> 40301
        $this->getJson('/api/v1/settings/tenant', $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Admin views masked tenant settings
        $showRes = $this->getJson('/api/v1/settings/tenant', $this->authHeaders($this->acmeAdmin));
        $showRes->assertStatus(200)
            ->assertJsonPath('data.code', 'acme_global')
            ->assertJsonPath('data.default_timezone', 'America/Los_Angeles');

        $maskedWebhook = (string) $showRes->json('data.settings.dingtalk_webhook_url');
        $maskedSecret = (string) $showRes->json('data.settings.dingtalk_secret');
        $this->assertStringContainsString('****', $maskedWebhook);
        $this->assertStringContainsString('****', $maskedSecret);
        $this->assertStringNotContainsString('acme_mock_token_1234567890', (string) $showRes->getContent());
        $this->assertStringNotContainsString('SECacme9876543210secret', (string) $showRes->getContent());

        // Update with masked placeholders preserves underlying secrets
        $updateRes = $this->putJson('/api/v1/settings/tenant', [
            'default_timezone' => 'UTC',
            'settings' => [
                'approval_budget_threshold' => 2500,
                'max_effective_cpc_multiplier_warn' => 3.0,
                'circuit_breaker_daily_spend_pct' => 130,
                'dingtalk_webhook_url' => $maskedWebhook,
                'dingtalk_secret' => $maskedSecret,
                'custom_alias_flag' => true,
            ],
        ], $this->authHeaders($this->acmeAdmin));

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.default_timezone', 'UTC')
            ->assertJsonPath('data.settings.approval_budget_threshold', 2500)
            ->assertJsonPath('data.settings.custom_alias_flag', true);

        $this->assertStringNotContainsString('acme_mock_token_1234567890', (string) $updateRes->getContent());
        $this->assertStringNotContainsString('SECacme9876543210secret', (string) $updateRes->getContent());

        $freshAcme = $this->acme->fresh();
        $this->assertNotNull($freshAcme);
        $this->assertSame('https://oapi.dingtalk.com/robot/send?access_token=acme_mock_token_1234567890', $freshAcme->settings['dingtalk_webhook_url'] ?? null);
        $this->assertSame('SECacme9876543210secret', $freshAcme->settings['dingtalk_secret'] ?? null);
        $this->assertSame(2500, $freshAcme->settings['approval_budget_threshold'] ?? null);
        $this->assertTrue((bool) ($freshAcme->settings['custom_alias_flag'] ?? false));

        // Audit log records diff without raw secrets
        $audit = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('module', 'settings')
            ->where('action', 'update_tenant_settings')
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('America/Los_Angeles', $audit->diff['default_timezone']['before'] ?? null);
        $this->assertSame('UTC', $audit->diff['default_timezone']['after'] ?? null);
        $auditSerialized = json_encode($audit->toArray());
        $this->assertIsString($auditSerialized);
        $this->assertStringNotContainsString('acme_mock_token_1234567890', $auditSerialized);
        $this->assertStringNotContainsString('SECacme9876543210secret', $auditSerialized);

        // Verify Carbon usage sanity for timestamps
        $this->assertInstanceOf(Carbon::class, $audit->created_at);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user, ?int $tenantId = null): array
    {
        $this->app['auth']->forgetGuards();

        if (! isset($this->tokenCache[$user->id])) {
            $this->tokenCache[$user->id] = $user->createToken('settings-feature-test')->plainTextToken;
        }

        $headers = [
            'Authorization' => 'Bearer '.$this->tokenCache[$user->id],
        ];

        if ($tenantId !== null) {
            $headers['X-Tenant-Id'] = (string) $tenantId;
        }

        return $headers;
    }
}
