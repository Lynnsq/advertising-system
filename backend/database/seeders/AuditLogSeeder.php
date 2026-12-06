<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AdAccount;
use App\Models\AuditLog;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class AuditLogSeeder extends Seeder
{
    public function run(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->first();
        $nova = Tenant::query()->where('code', 'nova_brands')->first();

        $superAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'superadmin@adops.test')->first();
        $acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->first();
        $acmeStore = $acme instanceof Tenant
            ? Store::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('code', 'WM-US-3P-01')->first()
            : null;
        $acmeAccount = $acme instanceof Tenant
            ? AdAccount::withoutGlobalScopes()->where('tenant_id', $acme->id)->where('external_id', 'WM-ACC-1001')->first()
            : null;

        $entries = [
            [
                'trace_id' => 'seed-audit-platform-001',
                'tenant_id' => null,
                'actor_type' => 'human',
                'user_id' => $superAdmin?->id,
                'actor_name' => $superAdmin?->name ?? 'Platform Super Admin',
                'module' => 'platform',
                'action' => 'create_tenant',
                'auditable_type' => Tenant::class,
                'auditable_id' => $acme?->id,
                'before_snapshot' => null,
                'after_snapshot' => [
                    'code' => 'acme_global',
                    'name' => 'Acme Global Commerce',
                    'default_currency' => 'USD',
                    'status' => 'active',
                ],
                'diff' => [
                    'code' => ['before' => null, 'after' => 'acme_global'],
                    'name' => ['before' => null, 'after' => 'Acme Global Commerce'],
                    'status' => ['before' => null, 'after' => 'active'],
                ],
                'execution_status' => 'success',
                'api_latency_ms' => 24,
                'error_message' => null,
                'ip_address' => '127.0.0.1',
                'created_at' => Carbon::parse('2026-12-01T08:00:00Z'),
            ],
            [
                'trace_id' => 'seed-audit-human-001',
                'tenant_id' => $acme?->id,
                'actor_type' => 'human',
                'user_id' => $acmeAdmin?->id,
                'actor_name' => $acmeAdmin?->name ?? 'Acme Tenant Admin',
                'module' => 'settings',
                'action' => 'update_store',
                'auditable_type' => Store::class,
                'auditable_id' => $acmeStore?->id,
                'before_snapshot' => [
                    'code' => 'WM-US-3P-01',
                    'name' => 'Acme Walmart US',
                    'status' => 'active',
                ],
                'after_snapshot' => [
                    'code' => 'WM-US-3P-01',
                    'name' => 'Acme Walmart US 3P',
                    'status' => 'active',
                ],
                'diff' => [
                    'name' => ['before' => 'Acme Walmart US', 'after' => 'Acme Walmart US 3P'],
                ],
                'execution_status' => 'success',
                'api_latency_ms' => 18,
                'error_message' => null,
                'ip_address' => '10.0.1.12',
                'created_at' => Carbon::parse('2026-12-01T09:15:00Z'),
            ],
            [
                'trace_id' => 'seed-audit-rule-001',
                'tenant_id' => $acme?->id,
                'actor_type' => 'rule',
                'user_id' => null,
                'actor_name' => 'Automation Rule Engine',
                'module' => 'automation',
                'action' => 'dry_run_budget_guard',
                'auditable_type' => AdAccount::class,
                'auditable_id' => $acmeAccount?->id,
                'before_snapshot' => ['daily_cap_pct' => 100],
                'after_snapshot' => ['daily_cap_pct' => 120, 'dry_run' => true],
                'diff' => [
                    'daily_cap_pct' => ['before' => 100, 'after' => 120],
                    'dry_run' => ['before' => null, 'after' => true],
                ],
                'execution_status' => 'success',
                'api_latency_ms' => 11,
                'error_message' => null,
                'ip_address' => null,
                'created_at' => Carbon::parse('2026-12-01T10:30:00Z'),
            ],
            [
                'trace_id' => 'seed-audit-system-001',
                'tenant_id' => $acme?->id,
                'actor_type' => 'system',
                'user_id' => null,
                'actor_name' => 'System',
                'module' => 'tenancy',
                'action' => 'provision_default_roles',
                'auditable_type' => Tenant::class,
                'auditable_id' => $acme?->id,
                'before_snapshot' => null,
                'after_snapshot' => ['roles' => ['tenant_admin', 'ad_operator', 'analyst']],
                'diff' => [
                    'roles' => ['before' => null, 'after' => ['tenant_admin', 'ad_operator', 'analyst']],
                ],
                'execution_status' => 'success',
                'api_latency_ms' => 35,
                'error_message' => null,
                'ip_address' => null,
                'created_at' => Carbon::parse('2026-12-01T08:05:00Z'),
            ],
            [
                'trace_id' => 'seed-audit-sync-001',
                'tenant_id' => $acme?->id,
                'actor_type' => 'external_sync',
                'user_id' => null,
                'actor_name' => 'External Ad Platform Sync',
                'module' => 'settings',
                'action' => 'sync_ad_account_metadata',
                'auditable_type' => AdAccount::class,
                'auditable_id' => $acmeAccount?->id,
                'before_snapshot' => ['sync_status' => 'idle'],
                'after_snapshot' => ['sync_status' => 'synced'],
                'diff' => [
                    'sync_status' => ['before' => 'idle', 'after' => 'synced'],
                ],
                'execution_status' => 'success',
                'api_latency_ms' => 142,
                'error_message' => null,
                'ip_address' => null,
                'created_at' => Carbon::parse('2026-12-01T11:00:00Z'),
            ],
            [
                'trace_id' => 'seed-audit-nova-001',
                'tenant_id' => $nova?->id,
                'actor_type' => 'system',
                'user_id' => null,
                'actor_name' => 'System',
                'module' => 'tenancy',
                'action' => 'provision_default_roles',
                'auditable_type' => Tenant::class,
                'auditable_id' => $nova?->id,
                'before_snapshot' => null,
                'after_snapshot' => ['roles' => ['tenant_admin', 'ad_operator', 'analyst']],
                'diff' => [
                    'roles' => ['before' => null, 'after' => ['tenant_admin', 'ad_operator', 'analyst']],
                ],
                'execution_status' => 'success',
                'api_latency_ms' => 29,
                'error_message' => null,
                'ip_address' => null,
                'created_at' => Carbon::parse('2026-12-01T08:10:00Z'),
            ],
        ];

        foreach ($entries as $entry) {
            AuditLog::withoutGlobalScope(AuditLogScope::class)->firstOrCreate(
                ['trace_id' => $entry['trace_id']],
                $entry,
            );
        }
    }
}
