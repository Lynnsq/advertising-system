<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantRoleProvisioner;
use App\Models\AdAccount;
use App\Models\AdPlatform;
use App\Models\DataPermissionScope;
use App\Models\Department;
use App\Models\PlatformCredential;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

class TenantAndOrganizationSeeder extends Seeder
{
    public function run(): void
    {
        $tenantContext = app(TenantContext::class);
        $dataScopeResolver = app(DataScopeResolver::class);
        $roleProvisioner = app(TenantRoleProvisioner::class);

        $tenantContext->runWithoutTenantScope(function () use ($tenantContext, $dataScopeResolver, $roleProvisioner): void {
            $dataScopeResolver->withoutAdDataScope(function () use ($tenantContext, $roleProvisioner): void {
                $walmart = AdPlatform::query()->where('code', 'walmart_connect')->firstOrFail();

                $acme = Tenant::query()->updateOrCreate(
                    ['code' => 'acme_global'],
                    [
                        'name' => 'Acme Global Commerce',
                        'status' => 'active',
                        'default_currency' => 'USD',
                        'default_timezone' => 'America/Los_Angeles',
                        'settings' => [
                            'approval_enabled' => true,
                            'approval_budget_threshold' => 1000,
                            'approval_budget_increase_amount' => 200,
                            'approval_budget_increase_pct' => 50,
                            'approval_batch_pause_threshold' => 2,
                            'max_effective_cpc_multiplier_warn' => 2.5,
                            'circuit_breaker_daily_spend_pct' => 120,
                            'dingtalk_webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=acme_mock_token_1234567890',
                            'dingtalk_secret' => 'SECacme9876543210secret',
                        ],
                    ],
                );

                $nova = Tenant::query()->updateOrCreate(
                    ['code' => 'nova_brands'],
                    [
                        'name' => 'Nova Cross-Border Brands',
                        'status' => 'active',
                        'default_currency' => 'USD',
                        'default_timezone' => 'America/New_York',
                        'settings' => [
                            'approval_enabled' => true,
                            'approval_budget_threshold' => 1500,
                            'approval_budget_increase_amount' => 300,
                            'approval_budget_increase_pct' => 50,
                            'approval_batch_pause_threshold' => 2,
                            'max_effective_cpc_multiplier_warn' => 2.5,
                            'circuit_breaker_daily_spend_pct' => 115,
                            'dingtalk_webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=nova_mock_token_0987654321',
                            'dingtalk_secret' => 'SECnova1234567890secret',
                        ],
                    ],
                );

                // Departments for Acme Global
                $growthMarketing = $this->upsertDepartment($acme->id, null, 'Growth Marketing', 10);
                $us3pTeam = $this->upsertDepartment($acme->id, $growthMarketing->id, 'US 3P Growth Team', 11);
                $us1pTeam = $this->upsertDepartment($acme->id, $growthMarketing->id, 'US 1P Brand Team', 12);
                $dataAnalytics = $this->upsertDepartment($acme->id, $growthMarketing->id, 'Data & Analytics', 13);

                // Departments for Nova Brands
                $novaAdOps = $this->upsertDepartment($nova->id, null, 'Nova Ad Ops', 10);

                // Roles per tenant
                $acmeRoles = $roleProvisioner->provisionDefaults($acme);
                $novaRoles = $roleProvisioner->provisionDefaults($nova);

                // 5 deterministic test accounts
                $this->upsertUser([
                    'tenant_id' => null,
                    'department_id' => null,
                    'name' => 'Platform Super Admin',
                    'email' => 'superadmin@adops.test',
                    'is_platform_admin' => true,
                    'status' => 'active',
                    'locale' => 'zh-CN',
                    'theme' => 'light',
                    'timezone' => 'America/Los_Angeles',
                ]);

                $acmeAdmin = $this->upsertUser([
                    'tenant_id' => $acme->id,
                    'department_id' => $growthMarketing->id,
                    'name' => 'Acme Tenant Admin',
                    'email' => 'admin@acme.test',
                    'is_platform_admin' => false,
                    'status' => 'active',
                    'locale' => 'zh-CN',
                    'theme' => 'light',
                    'timezone' => 'America/Los_Angeles',
                ]);

                $acmeOperator = $this->upsertUser([
                    'tenant_id' => $acme->id,
                    'department_id' => $us3pTeam->id,
                    'name' => 'Acme 3P Operator',
                    'email' => 'operator@acme.test',
                    'is_platform_admin' => false,
                    'status' => 'active',
                    'locale' => 'zh-CN',
                    'theme' => 'light',
                    'timezone' => 'America/Los_Angeles',
                ]);

                $acmeAnalyst = $this->upsertUser([
                    'tenant_id' => $acme->id,
                    'department_id' => $dataAnalytics->id,
                    'name' => 'Acme Data Analyst',
                    'email' => 'analyst@acme.test',
                    'is_platform_admin' => false,
                    'status' => 'active',
                    'locale' => 'en-US',
                    'theme' => 'light',
                    'timezone' => 'America/Los_Angeles',
                ]);

                $novaAdmin = $this->upsertUser([
                    'tenant_id' => $nova->id,
                    'department_id' => $novaAdOps->id,
                    'name' => 'Nova Tenant Admin',
                    'email' => 'admin@nova.test',
                    'is_platform_admin' => false,
                    'status' => 'active',
                    'locale' => 'en-US',
                    'theme' => 'dark',
                    'timezone' => 'America/New_York',
                ]);

                // Assign department leaders
                $growthMarketing->forceFill(['leader_user_id' => $acmeAdmin->id])->save();
                $us3pTeam->forceFill(['leader_user_id' => $acmeOperator->id])->save();
                $us1pTeam->forceFill(['leader_user_id' => $acmeAdmin->id])->save();
                $dataAnalytics->forceFill(['leader_user_id' => $acmeAnalyst->id])->save();
                $novaAdOps->forceFill(['leader_user_id' => $novaAdmin->id])->save();

                // Assign Spatie team roles
                $tenantContext->runInTenant($acme->id, static function () use ($acmeAdmin, $acmeOperator, $acmeAnalyst): void {
                    $acmeAdmin->syncRoles(['tenant_admin']);
                    $acmeOperator->syncRoles(['ad_operator']);
                    $acmeAnalyst->syncRoles(['analyst']);
                });

                $tenantContext->runInTenant($nova->id, static function () use ($novaAdmin): void {
                    $novaAdmin->syncRoles(['tenant_admin']);
                });

                // Acme Global Stores
                $wmUs3p = $this->upsertStore($acme->id, $walmart->id, 'WM-US-3P-01', [
                    'name' => 'Acme Walmart US 3P',
                    'marketplace' => 'US',
                    'seller_type' => '3p_seller',
                    'seller_id' => 'WM-SELLER-8801',
                    'currency' => 'USD',
                    'timezone' => 'America/Los_Angeles',
                    'status' => 'active',
                ]);

                $wmUs1p = $this->upsertStore($acme->id, $walmart->id, 'WM-US-1P-01', [
                    'name' => 'Acme Walmart US 1P',
                    'marketplace' => 'US',
                    'seller_type' => '1p_supplier',
                    'seller_id' => 'WM-SUPPLIER-9901',
                    'currency' => 'USD',
                    'timezone' => 'America/Los_Angeles',
                    'status' => 'active',
                ]);

                $wmCa3p = $this->upsertStore($acme->id, $walmart->id, 'WM-CA-3P-01', [
                    'name' => 'Acme Walmart CA 3P',
                    'marketplace' => 'CA',
                    'seller_type' => '3p_seller',
                    'seller_id' => 'WM-SELLER-CA01',
                    'currency' => 'CAD',
                    'timezone' => 'America/New_York',
                    'status' => 'active',
                ]);

                // Acme Global Credentials
                $acmePrimaryCred = $this->upsertCredential($acme->id, $walmart->id, 'Acme Walmart Primary OAuth2', [
                    'auth_type' => 'oauth2',
                    'credentials_encrypted' => [
                        'client_id' => 'wm_acme_client_live_001',
                        'client_secret' => 'wm_acme_secret_live_99887766',
                        'consumer_id' => 'acme-consumer-001',
                    ],
                    'status' => 'active',
                    'expires_at' => Carbon::now('UTC')->addMonths(6),
                    'last_verified_at' => Carbon::now('UTC'),
                ]);

                $this->upsertCredential($acme->id, $walmart->id, 'Acme Walmart Expired Test Credential', [
                    'auth_type' => 'oauth2',
                    'credentials_encrypted' => [
                        'client_id' => 'wm_acme_client_expired_002',
                        'client_secret' => 'wm_acme_secret_invalid_002',
                        'consumer_id' => 'acme-consumer-002',
                    ],
                    'status' => 'expired',
                    'expires_at' => Carbon::now('UTC')->subDays(7),
                    'last_verified_at' => Carbon::now('UTC')->subDays(14),
                ]);

                // Acme Global Ad Accounts
                $acc1001 = $this->upsertAdAccount($acme->id, $walmart->id, 'WM-ACC-1001', [
                    'store_id' => $wmUs3p->id,
                    'credential_id' => $acmePrimaryCred->id,
                    'name' => 'Acme Home 3P',
                    'account_type' => '3p_seller',
                    'brand' => 'Acme Home',
                    'product_line' => 'Home & Living',
                    'owner_user_id' => $acmeOperator->id,
                    'marketplace' => 'US',
                    'currency' => 'USD',
                    'timezone' => 'America/Los_Angeles',
                    'status' => 'active',
                    'sync_status' => 'synced',
                    'last_synced_at' => Carbon::now('UTC')->subMinutes(15),
                    'extra_attributes' => ['advertiser_type' => 'seller', 'auto_bidding_enabled' => true],
                ]);

                $this->upsertAdAccount($acme->id, $walmart->id, 'WM-ACC-1002', [
                    'store_id' => $wmUs3p->id,
                    'credential_id' => $acmePrimaryCred->id,
                    'name' => 'Acme Kitchen 3P',
                    'account_type' => '3p_seller',
                    'brand' => 'Acme Kitchen',
                    'product_line' => 'Kitchen Appliances',
                    'owner_user_id' => $acmeAdmin->id,
                    'marketplace' => 'US',
                    'currency' => 'USD',
                    'timezone' => 'America/Los_Angeles',
                    'status' => 'active',
                    'sync_status' => 'synced',
                    'last_synced_at' => Carbon::now('UTC')->subMinutes(20),
                    'extra_attributes' => ['advertiser_type' => 'seller', 'auto_bidding_enabled' => true],
                ]);

                $this->upsertAdAccount($acme->id, $walmart->id, 'WM-ACC-1003', [
                    'store_id' => $wmUs1p->id,
                    'credential_id' => $acmePrimaryCred->id,
                    'name' => 'Acme Pro 1P',
                    'account_type' => '1p_supplier',
                    'brand' => 'Acme Pro',
                    'product_line' => 'Tools & Hardware',
                    'owner_user_id' => $acmeAdmin->id,
                    'marketplace' => 'US',
                    'currency' => 'USD',
                    'timezone' => 'America/Los_Angeles',
                    'status' => 'active',
                    'sync_status' => 'synced',
                    'last_synced_at' => Carbon::now('UTC')->subMinutes(25),
                    'extra_attributes' => ['advertiser_type' => 'supplier', 'vendor_pack_tier' => 'enterprise'],
                ]);

                $this->upsertAdAccount($acme->id, $walmart->id, 'WM-ACC-1004', [
                    'store_id' => $wmCa3p->id,
                    'credential_id' => $acmePrimaryCred->id,
                    'name' => 'Acme Canada 3P',
                    'account_type' => '3p_seller',
                    'brand' => 'Acme Home',
                    'product_line' => 'Home & Living',
                    'owner_user_id' => $acmeAdmin->id,
                    'marketplace' => 'CA',
                    'currency' => 'CAD',
                    'timezone' => 'America/New_York',
                    'status' => 'active',
                    'sync_status' => 'idle',
                    'last_synced_at' => Carbon::now('UTC')->subHours(2),
                    'extra_attributes' => ['advertiser_type' => 'seller', 'region' => 'CA'],
                ]);

                // Nova Brands Store, Credential & Ad Account
                $novaStore = $this->upsertStore($nova->id, $walmart->id, 'NOVA-US-3P-01', [
                    'name' => 'Nova Walmart US 3P',
                    'marketplace' => 'US',
                    'seller_type' => '3p_seller',
                    'seller_id' => 'WM-NOVA-7701',
                    'currency' => 'USD',
                    'timezone' => 'America/New_York',
                    'status' => 'active',
                ]);

                $novaCred = $this->upsertCredential($nova->id, $walmart->id, 'Nova Walmart OAuth2', [
                    'auth_type' => 'oauth2',
                    'credentials_encrypted' => [
                        'client_id' => 'wm_nova_client_live_001',
                        'client_secret' => 'wm_nova_secret_live_55443322',
                        'consumer_id' => 'nova-consumer-001',
                    ],
                    'status' => 'active',
                    'expires_at' => Carbon::now('UTC')->addMonths(6),
                    'last_verified_at' => Carbon::now('UTC'),
                ]);

                $this->upsertAdAccount($nova->id, $walmart->id, 'NOVA-ACC-2001', [
                    'store_id' => $novaStore->id,
                    'credential_id' => $novaCred->id,
                    'name' => 'Nova Essentials 3P',
                    'account_type' => '3p_seller',
                    'brand' => 'Nova Essentials',
                    'product_line' => 'Personal Care',
                    'owner_user_id' => $novaAdmin->id,
                    'marketplace' => 'US',
                    'currency' => 'USD',
                    'timezone' => 'America/New_York',
                    'status' => 'active',
                    'sync_status' => 'synced',
                    'last_synced_at' => Carbon::now('UTC')->subMinutes(30),
                    'extra_attributes' => ['advertiser_type' => 'seller'],
                ]);

                $novaMxStore = $this->upsertStore($nova->id, $walmart->id, 'NOVA-MX-3P-01', [
                    'name' => 'Nova Walmart MX 3P',
                    'marketplace' => 'MX',
                    'seller_type' => '3p_seller',
                    'seller_id' => 'WM-NOVA-MX01',
                    'currency' => 'MXN',
                    'timezone' => 'America/Los_Angeles',
                    'status' => 'active',
                ]);

                $this->upsertAdAccount($nova->id, $walmart->id, 'NOVA-ACC-2002', [
                    'store_id' => $novaMxStore->id,
                    'credential_id' => $novaCred->id,
                    'name' => 'Nova Mexico 3P',
                    'account_type' => '3p_seller',
                    'brand' => 'Nova Home MX',
                    'product_line' => 'Home & Kitchen',
                    'owner_user_id' => $novaAdmin->id,
                    'marketplace' => 'MX',
                    'currency' => 'MXN',
                    'timezone' => 'America/Los_Angeles',
                    'status' => 'active',
                    'sync_status' => 'synced',
                    'last_synced_at' => Carbon::now('UTC')->subMinutes(35),
                    'extra_attributes' => ['advertiser_type' => 'seller', 'region' => 'MX'],
                ]);

                // Data Permission Scopes (idempotent natural key: tenant_id + subject_type + subject_id)
                $this->upsertDataScope($acme->id, 'role', $acmeRoles['tenant_admin']->id, 'all');
                $this->upsertDataScope($acme->id, 'department', $dataAnalytics->id, 'custom', [
                    'store_ids' => [$wmUs3p->id, $wmUs1p->id],
                ]);
                $this->upsertDataScope($acme->id, 'user', $acmeOperator->id, 'custom', [
                    'store_ids' => [$wmUs3p->id],
                    'ad_account_ids' => [$acc1001->id],
                ]);
                $this->upsertDataScope($nova->id, 'role', $novaRoles['tenant_admin']->id, 'all');
            });
        });
    }

    private function upsertDepartment(int $tenantId, ?int $parentId, string $name, int $sortOrder): Department
    {
        /** @var Department $department */
        $department = Department::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'parent_id' => $parentId,
                'name' => $name,
            ],
            [
                'sort_order' => $sortOrder,
            ],
        );

        return $department;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertUser(array $attributes): User
    {
        $email = (string) $attributes['email'];

        /** @var User|null $existing */
        $existing = User::withoutGlobalScope(TenantScope::class)
            ->where('email', $email)
            ->first();

        if ($existing instanceof User) {
            $updateData = $attributes;

            if (! Hash::check('Password123!', $existing->password)) {
                $updateData['password'] = Hash::make('Password123!');
            }

            if ($existing->email_verified_at === null) {
                $updateData['email_verified_at'] = Carbon::now('UTC');
            }

            $existing->forceFill($updateData)->save();

            return $existing;
        }

        /** @var User $created */
        $created = User::withoutGlobalScope(TenantScope::class)->create([
            ...$attributes,
            'password' => Hash::make('Password123!'),
            'email_verified_at' => Carbon::now('UTC'),
        ]);

        return $created;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertStore(int $tenantId, int $platformId, string $code, array $attributes): Store
    {
        /** @var Store $store */
        $store = Store::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'platform_id' => $platformId,
                'code' => $code,
            ],
            $attributes,
        );

        return $store;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertCredential(int $tenantId, int $platformId, string $name, array $attributes): PlatformCredential
    {
        /** @var PlatformCredential $credential */
        $credential = PlatformCredential::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'platform_id' => $platformId,
                'name' => $name,
            ],
            $attributes,
        );

        return $credential;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertAdAccount(int $tenantId, int $platformId, string $externalId, array $attributes): AdAccount
    {
        /** @var AdAccount $account */
        $account = AdAccount::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'platform_id' => $platformId,
                'external_id' => $externalId,
            ],
            $attributes,
        );

        return $account;
    }

    /**
     * @param  array<string, mixed>  $dimensions
     */
    private function upsertDataScope(
        int $tenantId,
        string $subjectType,
        int $subjectId,
        string $scopeMode,
        array $dimensions = [],
    ): void {
        DataPermissionScope::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ],
            [
                'scope_mode' => $scopeMode,
                'platform_ids' => $dimensions['platform_ids'] ?? null,
                'store_ids' => $dimensions['store_ids'] ?? null,
                'ad_account_ids' => $dimensions['ad_account_ids'] ?? null,
                'sku_list' => $dimensions['sku_list'] ?? null,
                'campaign_ids' => $dimensions['campaign_ids'] ?? null,
            ],
        );
    }
}
