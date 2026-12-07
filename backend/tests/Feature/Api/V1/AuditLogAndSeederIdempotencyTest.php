<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Models\AuditLog;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditLogAndSeederIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();
    }

    public function test_audit_logger_redacts_secrets_computes_diff_and_records_latency(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();

        /** @var AuditLogger $auditLogger */
        $auditLogger = app(AuditLogger::class);

        $before = [
            'name' => 'Acme Old Store',
            'password' => 'OldPassword123!',
            'client_secret' => 'old_super_secret_999',
            'token' => 'old_bearer_token_abc',
            'dingtalk_webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=old_ding_secret&sign=old_sign',
            'nested' => [
                'api_key' => 'old_nested_api_key',
                'refresh_token' => 'old_refresh_token',
            ],
        ];

        $after = [
            'name' => 'Acme New Store',
            'password' => 'NewPassword456!',
            'client_secret' => 'new_super_secret_888',
            'token' => 'new_bearer_token_xyz',
            'dingtalk_webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=new_ding_secret&sign=new_sign',
            'nested' => [
                'api_key' => 'new_nested_api_key',
                'refresh_token' => 'new_refresh_token',
            ],
        ];

        $log = $auditLogger->log(
            module: 'settings',
            action: 'update_secret_config',
            auditableType: Tenant::class,
            auditableId: $acme->id,
            before: $before,
            after: $after,
            actorType: 'human',
            executionStatus: 'success',
            apiLatencyMs: 42,
            tenantId: (int) $acme->id,
            actor: $acmeAdmin,
        );

        $serialized = json_encode($log->toArray());
        $this->assertIsString($serialized);

        foreach ([
            'OldPassword123!',
            'NewPassword456!',
            'old_super_secret_999',
            'new_super_secret_888',
            'old_bearer_token_abc',
            'new_bearer_token_xyz',
            'old_ding_secret',
            'new_ding_secret',
            'old_sign',
            'new_sign',
            'old_nested_api_key',
            'new_nested_api_key',
            'old_refresh_token',
            'new_refresh_token',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }

        $this->assertSame('***REDACTED***', $log->after_snapshot['client_secret'] ?? null);
        $this->assertSame('***REDACTED***', $log->after_snapshot['token'] ?? null);
        $this->assertSame('***REDACTED***', $log->after_snapshot['nested']['api_key'] ?? null);
        $this->assertSame(
            'https://oapi.dingtalk.com/robot/send?access_token=***REDACTED***&sign=***REDACTED***',
            $log->after_snapshot['dingtalk_webhook_url'] ?? null,
        );
        $this->assertSame('Acme Old Store', $log->diff['name']['before'] ?? null);
        $this->assertSame('Acme New Store', $log->diff['name']['after'] ?? null);
        $this->assertArrayNotHasKey('password', $log->diff ?? []);
        $this->assertSame(42, $log->api_latency_ms);
        $this->assertNotEmpty($log->trace_id);

        // HTTP request latency is also automatically populated by AuditLogger
        $token = $this->loginAndGetToken('admin@acme.test');
        $deptResp = $this->withToken($token)->postJson('/api/v1/iam/departments', [
            'name' => 'Audit Latency Check Dept',
        ]);
        $deptResp->assertStatus(201);
        $traceId = (string) $deptResp->headers->get('X-Trace-Id');

        $httpAudit = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('trace_id', $traceId)
            ->where('action', 'create_department')
            ->first();
        $this->assertInstanceOf(AuditLog::class, $httpAudit);
        $this->assertIsInt($httpAudit->api_latency_ms);
        $this->assertGreaterThanOrEqual(0, $httpAudit->api_latency_ms);
    }

    public function test_audit_log_filtering_and_tenant_isolation(): void
    {
        $acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $novaLog = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $nova->id)
            ->firstOrFail();
        $platformLog = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->whereNull('tenant_id')
            ->firstOrFail();
        $acmeRuleLog = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $acme->id)
            ->where('actor_type', 'rule')
            ->firstOrFail();

        $analystToken = $this->loginAndGetToken('analyst@acme.test');

        // Filter by actor_type across all 4 seeded actor types
        foreach (['human', 'rule', 'system', 'external_sync'] as $actorType) {
            $resp = $this->withToken($analystToken)->getJson("/api/v1/audit-logs?actor_type={$actorType}");
            $resp->assertStatus(200)
                ->assertJsonPath('code', ApiResponse::CODE_OK);
            $items = (array) $resp->json('data.items');
            $this->assertNotEmpty($items);
            foreach ($items as $item) {
                $this->assertSame($actorType, $item['actor_type']);
                $this->assertSame($acme->id, $item['tenant_id']);
            }
        }

        // Filter by trace_id & execution_status
        $traceResp = $this->withToken($analystToken)
            ->getJson('/api/v1/audit-logs?trace_id=seed-audit-rule-001&execution_status=success');
        $traceResp->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $acmeRuleLog->id);

        // Show single own-tenant log
        $this->withToken($analystToken)
            ->getJson("/api/v1/audit-logs/{$acmeRuleLog->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.trace_id', 'seed-audit-rule-001');

        // Cross-tenant Nova log and Platform log are isolated -> 40401
        $this->withToken($analystToken)
            ->getJson("/api/v1/audit-logs/{$novaLog->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        $this->withToken($analystToken)
            ->getJson("/api/v1/audit-logs/{$platformLog->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Platform admin without X-Tenant-Id sees all tenants + platform logs
        app('auth')->forgetGuards();
        $superToken = $this->loginAndGetToken('superadmin@adops.test');
        $globalResp = $this->withToken($superToken)->getJson('/api/v1/audit-logs?per_page=100');
        $globalResp->assertStatus(200);
        $globalTraceIds = collect((array) $globalResp->json('data.items'))->pluck('trace_id')->all();
        $this->assertContains('seed-audit-platform-001', $globalTraceIds);
        $this->assertContains('seed-audit-nova-001', $globalTraceIds);
        $this->assertContains('seed-audit-rule-001', $globalTraceIds);

        // Platform admin with X-Tenant-Id = Nova isolates to Nova only
        $novaScopedResp = $this->withToken($superToken)
            ->withHeader('X-Tenant-Id', (string) $nova->id)
            ->getJson('/api/v1/audit-logs?per_page=100');
        $novaScopedResp->assertStatus(200);
        $novaItems = (array) $novaScopedResp->json('data.items');
        $this->assertNotEmpty($novaItems);
        foreach ($novaItems as $item) {
            $this->assertSame($nova->id, $item['tenant_id']);
        }
    }

    public function test_double_database_seeder_execution_is_100_percent_idempotent(): void
    {
        $tables = [
            'tenants' => 2,
            'departments' => 5,
            'users' => 5,
            'roles' => 6,
            'permissions' => 69,
            'data_permission_scopes' => 5,
            'audit_logs' => 8,
            'ad_platforms' => 2,
            'stores' => 5,
            'platform_credentials' => 3,
            'ad_accounts' => 6,
            'exchange_rates' => 6,
            'system_dictionaries' => 21,
            'catalog_products' => 16,
            'ad_campaigns' => 15,
            'ad_groups' => 18,
            'ad_items' => 24,
            'ad_keywords' => 30,
            'ad_negative_keywords' => 12,
            'store_daily_sales' => 450,
            'ad_daily_metrics' => 8820,
            'ad_placement_daily_metrics' => 16200,
            'ad_search_term_metrics' => 600,
            'ad_event_annotations' => 27,
            'async_tasks' => 0,
            'automation_rules' => 6,
            'automation_rule_runs' => 5,
            'dayparting_schedules' => 4,
            'alert_rules' => 6,
            'alert_logs' => 6,
            'ad_creatives' => 11,
            'dss_line_items' => 5,
            'approval_requests' => 6,
            'reconciliation_logs' => 3,
        ];

        $firstCounts = [];
        foreach ($tables as $table => $expectedCount) {
            $count = DB::table($table)->count();
            $this->assertSame($expectedCount, $count, "Unexpected initial seeded count for {$table}");
            $firstCounts[$table] = $count;
        }
        $firstCounts['role_has_permissions'] = DB::table('role_has_permissions')->count();
        $firstCounts['model_has_roles'] = DB::table('model_has_roles')->count();

        $firstMetricSums = DB::table('ad_daily_metrics')
            ->selectRaw('SUM(spend) AS sum_spend, SUM(sales_14d) AS sum_sales_14d')
            ->first();

        // Execute DatabaseSeeder a second time
        $this->seed(DatabaseSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($firstCounts as $table => $expectedCount) {
            $this->assertSame(
                $expectedCount,
                DB::table($table)->count(),
                "Table {$table} row count changed after second DatabaseSeeder execution",
            );
        }

        $secondMetricSums = DB::table('ad_daily_metrics')
            ->selectRaw('SUM(spend) AS sum_spend, SUM(sales_14d) AS sum_sales_14d')
            ->first();
        $this->assertSame((string) $firstMetricSums?->sum_spend, (string) $secondMetricSums?->sum_spend);
        $this->assertSame((string) $firstMetricSums?->sum_sales_14d, (string) $secondMetricSums?->sum_sales_14d);

        // Verify 90-day metric invariants (BCMath exactness & attribution window monotonicity)
        $this->assertSame(
            0,
            DB::table('ad_daily_metrics')
                ->whereRaw('sales_3d <> advertised_sales_3d + other_sales_3d OR sales_14d <> advertised_sales_14d + other_sales_14d OR sales_30d <> advertised_sales_30d + other_sales_30d OR sales_3d > sales_14d OR sales_14d > sales_30d OR orders_3d > orders_14d OR orders_14d > orders_30d OR clicks > impressions')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('ad_placement_daily_metrics')
                ->whereRaw('sales_3d <> advertised_sales_3d + other_sales_3d OR sales_14d <> advertised_sales_14d + other_sales_14d OR sales_30d <> advertised_sales_30d + other_sales_30d OR sales_3d > sales_14d OR sales_14d > sales_30d OR orders_3d > orders_14d OR orders_14d > orders_30d OR clicks > impressions')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('store_daily_sales')->whereRaw('organic_sales > total_sales')->count(),
        );

        $dateBounds = DB::table('ad_daily_metrics')
            ->selectRaw('MIN(metric_date) AS min_date, MAX(metric_date) AS max_date, COUNT(DISTINCT metric_date) AS distinct_days')
            ->first();
        $this->assertNotNull($dateBounds);
        $this->assertSame('2026-09-08', $dateBounds->min_date);
        $this->assertSame('2026-12-06', $dateBounds->max_date);
        $this->assertSame(90, (int) $dateBounds->distinct_days);

        // Verify walmart_thresholds dictionaries & Nova MX store/account (without altering Acme)
        $this->assertSame(9, DB::table('system_dictionaries')->where('group_code', 'walmart_thresholds')->count());
        $acmeId = DB::table('tenants')->where('code', 'acme_global')->value('id');
        $novaId = DB::table('tenants')->where('code', 'nova_brands')->value('id');
        $this->assertSame(3, DB::table('stores')->where('tenant_id', $acmeId)->count());
        $this->assertSame(4, DB::table('ad_accounts')->where('tenant_id', $acmeId)->count());
        $this->assertSame(1, DB::table('stores')->where('tenant_id', $novaId)->where('code', 'NOVA-MX-3P-01')->where('currency', 'MXN')->count());
        $this->assertSame(1, DB::table('ad_accounts')->where('tenant_id', $novaId)->where('external_id', 'NOVA-ACC-2002')->where('currency', 'MXN')->count());

        // Verify Phase 4 dayparting_enabled flag & creative spec_passed metadata after double seeding
        $cmp1001Extra = json_decode((string) DB::table('ad_campaigns')->where('external_id', 'CMP-ACME-1001')->value('extra_attributes'), true);
        $cmp1006Extra = json_decode((string) DB::table('ad_campaigns')->where('external_id', 'CMP-ACME-1006')->value('extra_attributes'), true);
        $this->assertTrue($cmp1001Extra['dayparting_enabled'] ?? false);
        $this->assertFalse($cmp1006Extra['dayparting_enabled'] ?? true);

        $approvedMeta = json_decode((string) DB::table('ad_creatives')->where('seed_key', 'seed-creative-acme-sb-approved')->value('media_meta'), true);
        $rejectedMeta = json_decode((string) DB::table('ad_creatives')->where('seed_key', 'seed-creative-acme-sb-rejected')->value('media_meta'), true);
        $this->assertTrue($approvedMeta['spec_passed'] ?? false);
        $this->assertFalse($rejectedMeta['spec_passed'] ?? true);

        // Verify login still works cleanly after double seeding
        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@acme.test',
            'password' => 'Password123!',
        ])->assertStatus(200)->assertJsonPath('data.roles', ['tenant_admin']);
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
