<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\SendAlertNotificationJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdDailyMetric;
use App\Models\AdEventAnnotation;
use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\AuditLog;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AlertsAndCircuitBreakerTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    private AdAccount $acc1001;

    private AdAccount $acc1003;

    /**
     * @var array<int, string>
     */
    private array $tokenCache = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();

        $this->acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $this->nova = Tenant::query()->where('code', 'nova_brands')->firstOrFail();

        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        $this->novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach ([$this->acc1001->id, $this->acc1003->id] as $id) {
            $limiter->reset((int) $id);
        }
    }

    public function test_alert_rules_and_logs_crud_multitenancy_and_ad_data_scope(): void
    {
        // Restricted operator CANNOT create tenant-wide rule (ad_account_id === null) -> 40301
        $this->postJson('/api/v1/alerts/rules', [
            'ad_account_id' => null,
            'name' => 'Tenant-wide Attempt',
            'metric_type' => 'burn_rate',
            'severity' => 'critical',
            'threshold_value' => 110,
        ], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Restricted operator CANNOT create rule on out-of-scope 1P account -> 40301
        $this->postJson('/api/v1/alerts/rules', [
            'ad_account_id' => $this->acc1003->id,
            'name' => 'Out-of-Scope 1P Rule',
            'metric_type' => 'cpc_spike',
            'threshold_value' => 30,
        ], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Operator CAN create rule on in-scope WM-ACC-1001
        $createRes = $this->postJson('/api/v1/alerts/rules', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Operator Scoped Burn Alert',
            'metric_type' => 'burn_rate',
            'severity' => 'warning',
            'threshold_value' => 95,
            'delivery_mode' => 'mock',
        ], $this->authHeaders($this->acmeOperator))->assertStatus(201);

        $opRuleId = (int) $createRes->json('data.id');
        $this->assertSame($this->acc1001->id, $createRes->json('data.ad_account_id'));

        // Seeded tenant-wide rule, 1P rule, and Nova rule isolation
        $tenantWideRule = AlertRule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-alert-rule-acme-api-failure')
            ->firstOrFail();

        $onePRule = AlertRule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-alert-rule-acme-cvr-drop')
            ->firstOrFail();

        $novaRule = AlertRule::withoutGlobalScopes()
            ->where('tenant_id', $this->nova->id)
            ->where('seed_key', 'seed-alert-rule-nova-burn-rate')
            ->firstOrFail();

        $tenantWideLog = AlertLog::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-alert-log-acme-api-failure')
            ->firstOrFail();

        $onePLog = AlertLog::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-alert-log-acme-cvr-drop')
            ->firstOrFail();

        $novaLog = AlertLog::withoutGlobalScopes()
            ->where('tenant_id', $this->nova->id)
            ->where('seed_key', 'seed-alert-log-nova-burn-rate')
            ->firstOrFail();

        // Operator index excludes tenant-wide, 1P, and Nova rules/logs
        $opRuleIds = collect($this->getJson('/api/v1/alerts/rules', $this->authHeaders($this->acmeOperator))->assertStatus(200)->json('data.items'))
            ->pluck('id')->all();
        $this->assertContains($opRuleId, $opRuleIds);
        $this->assertNotContains($tenantWideRule->id, $opRuleIds);
        $this->assertNotContains($onePRule->id, $opRuleIds);
        $this->assertNotContains($novaRule->id, $opRuleIds);

        $opLogIds = collect($this->getJson('/api/v1/alerts/logs', $this->authHeaders($this->acmeOperator))->assertStatus(200)->json('data.items'))
            ->pluck('id')->all();
        $this->assertNotContains($tenantWideLog->id, $opLogIds);
        $this->assertNotContains($onePLog->id, $opLogIds);
        $this->assertNotContains($novaLog->id, $opLogIds);

        // Operator gets 40301 on tenant-wide & 1P rules and logs; 40401 on cross-tenant
        $this->getJson("/api/v1/alerts/rules/{$tenantWideRule->id}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/alerts/rules/{$onePRule->id}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/alerts/logs/{$tenantWideLog->id}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/alerts/logs/{$onePLog->id}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->getJson("/api/v1/alerts/rules/{$novaRule->id}", $this->authHeaders($this->acmeAdmin))
            ->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        $this->getJson("/api/v1/alerts/logs/{$novaLog->id}", $this->authHeaders($this->acmeAdmin))
            ->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Admin CAN access tenant-wide and 1P rules & delete operator rule
        $this->getJson("/api/v1/alerts/rules/{$tenantWideRule->id}", $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $this->deleteJson("/api/v1/alerts/rules/{$opRuleId}", [], $this->authHeaders($this->acmeAdmin))->assertStatus(200);

        // Analyst can view logs/rules (200) but gets 40301 on writes/test/evaluate
        $this->getJson('/api/v1/alerts/rules', $this->authHeaders($this->acmeAnalyst))->assertStatus(200);
        $this->getJson('/api/v1/alerts/logs', $this->authHeaders($this->acmeAnalyst))->assertStatus(200);
        $this->postJson('/api/v1/alerts/rules', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Analyst Denied',
            'metric_type' => 'burn_rate',
            'threshold_value' => 100,
        ], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->postJson('/api/v1/alerts/test-dingtalk', ['delivery_mode' => 'mock'], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->postJson('/api/v1/alerts/evaluate', ['dry_run' => true], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_webhook_encryption_masking_audit_redaction_and_masked_update_preservation(): void
    {
        $adminHeaders = $this->authHeaders($this->acmeAdmin);

        $rawToken = 'super_live_dingtalk_token_abc123xyz';
        $rawUrl = "https://oapi.dingtalk.com/robot/send?access_token={$rawToken}";
        $rawSecret = 'SEC_very_secret_hmac_key_9988';

        $createRes = $this->postJson('/api/v1/alerts/rules', [
            'ad_account_id' => null,
            'name' => 'Encrypted Webhook Rule',
            'metric_type' => 'burn_rate',
            'severity' => 'critical',
            'threshold_value' => 120,
            'delivery_mode' => 'real',
            'webhook_url' => $rawUrl,
            'webhook_secret' => $rawSecret,
        ], $adminHeaders);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.has_webhook_url', true)
            ->assertJsonPath('data.has_webhook_secret', true);

        $body = (string) $createRes->getContent();
        $this->assertStringNotContainsString($rawToken, $body);
        $this->assertStringNotContainsString($rawSecret, $body);

        $maskedUrl = (string) $createRes->json('data.masked_webhook_url');
        $this->assertStringContainsString('****', $maskedUrl);
        $this->assertSame($maskedUrl, $createRes->json('data.webhook_url_masked'));

        $ruleId = (int) $createRes->json('data.id');

        // Raw DB columns must store encrypted ciphertext, not plaintext
        $rawRow = DB::table('alert_rules')->where('id', $ruleId)->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame($rawUrl, $rawRow->webhook_url_encrypted);
        $this->assertNotSame($rawSecret, $rawRow->webhook_secret_encrypted);
        $this->assertStringNotContainsString($rawToken, (string) $rawRow->webhook_url_encrypted);
        $this->assertStringNotContainsString($rawSecret, (string) $rawRow->webhook_secret_encrypted);

        // Updating with masked **** placeholder & omitted secret preserves original encrypted values
        $updateRes = $this->putJson("/api/v1/alerts/rules/{$ruleId}", [
            'name' => 'Encrypted Webhook Rule Renamed',
            'webhook_url' => $maskedUrl,
            'webhook_secret' => null,
        ], $adminHeaders);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.name', 'Encrypted Webhook Rule Renamed')
            ->assertJsonPath('data.has_webhook_url', true)
            ->assertJsonPath('data.has_webhook_secret', true);

        $this->assertStringNotContainsString($rawToken, (string) $updateRes->getContent());
        $this->assertStringNotContainsString($rawSecret, (string) $updateRes->getContent());

        /** @var AlertRule $freshRule */
        $freshRule = AlertRule::withoutGlobalScopes()->findOrFail($ruleId);
        $this->assertSame($rawUrl, $freshRule->decryptedWebhookUrlSafely());
        $this->assertSame($rawSecret, $freshRule->decryptedWebhookSecretSafely());

        // Audit logs must never contain plaintext token or secret
        $audits = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('module', 'alerts')
            ->where('auditable_id', $ruleId)
            ->get();

        $this->assertGreaterThanOrEqual(2, $audits->count());
        foreach ($audits as $audit) {
            $serialized = (string) json_encode($audit->toArray());
            $this->assertStringNotContainsString($rawToken, $serialized);
            $this->assertStringNotContainsString($rawSecret, $serialized);
        }

        // clear_webhook clears both encrypted columns
        $this->putJson("/api/v1/alerts/rules/{$ruleId}", [
            'clear_webhook' => true,
        ], $adminHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.has_webhook_url', false)
            ->assertJsonPath('data.has_webhook_secret', false)
            ->assertJsonPath('data.masked_webhook_url', null);

        $cleared = $freshRule->fresh();
        $this->assertNotNull($cleared);
        $this->assertNull($cleared->decryptedWebhookUrlSafely());
        $this->assertNull($cleared->decryptedWebhookSecretSafely());
    }

    public function test_dingtalk_mock_and_real_signed_delivery_and_http_failure_handling(): void
    {
        $adminHeaders = $this->authHeaders($this->acmeAdmin);

        // 1. Mock mode creates alert_logs row without making outbound HTTP request
        Http::fake();
        $mockRes = $this->postJson('/api/v1/alerts/test-dingtalk', [
            'delivery_mode' => 'mock',
            'title' => 'Mock Alert Ping',
            'message' => 'Verifying local mock sink',
        ], $adminHeaders);

        $mockRes->assertStatus(200)
            ->assertJsonPath('data.success', true)
            ->assertJsonPath('data.delivery_mode', 'mock')
            ->assertJsonPath('data.delivery_status', 'mock_sent')
            ->assertJsonPath('data.http_status', 200)
            ->assertJsonPath('data.response_receipt.mock_sink', true)
            ->assertJsonPath('data.alert_log.delivery_status', 'mock_sent');

        Http::assertNothingSent();

        // 2. Real mode with Http::fake(): verify HMAC-SHA256 timestamp + sign and HTTP 200 / HTTP 500
        $liveToken = 'real_dingtalk_token_987654321';
        $liveSecret = 'SEC_live_signing_secret_4567';
        $liveUrl = "https://oapi.dingtalk.com/robot/send?access_token={$liveToken}";

        $ruleRes = $this->postJson('/api/v1/alerts/rules', [
            'ad_account_id' => $this->acc1001->id,
            'name' => 'Real Signed DingTalk Rule',
            'metric_type' => 'burn_rate',
            'severity' => 'critical',
            'threshold_value' => 100,
            'delivery_mode' => 'real',
            'webhook_url' => $liveUrl,
            'webhook_secret' => $liveSecret,
        ], $adminHeaders)->assertStatus(201);

        $realRuleId = (int) $ruleRes->json('data.id');

        Http::swap(new HttpFactory);
        Http::fake([
            'https://oapi.dingtalk.com/*' => Http::sequence()
                ->push(['errcode' => 0, 'errmsg' => 'ok'], 200)
                ->push(['errcode' => 500, 'errmsg' => 'upstream dingtalk error'], 500),
        ]);

        // First call -> HTTP 200 sent
        $realOk = $this->postJson('/api/v1/alerts/test-dingtalk', [
            'alert_rule_id' => $realRuleId,
            'delivery_mode' => 'real',
            'title' => 'Real Signed Ping',
        ], $adminHeaders);

        $realOk->assertStatus(200)
            ->assertJsonPath('data.success', true)
            ->assertJsonPath('data.delivery_mode', 'real')
            ->assertJsonPath('data.delivery_status', 'sent')
            ->assertJsonPath('data.http_status', 200)
            ->assertJsonPath('data.alert_log.delivery_status', 'sent');

        $this->assertStringNotContainsString($liveToken, (string) $realOk->getContent());
        $this->assertStringNotContainsString($liveSecret, (string) $realOk->getContent());

        Http::assertSent(function (HttpClientRequest $request) use ($liveSecret, $liveToken): bool {
            $url = $request->url();
            $queryStr = parse_url($url, PHP_URL_QUERY);
            if (! is_string($queryStr)) {
                return false;
            }
            parse_str($queryStr, $params);

            if (($params['access_token'] ?? null) !== $liveToken) {
                return false;
            }
            if (! isset($params['timestamp'], $params['sign'])) {
                return false;
            }

            $expectedSign = base64_encode(hash_hmac('sha256', $params['timestamp']."\n".$liveSecret, $liveSecret, true));

            return $params['sign'] === $expectedSign && ($request['msgtype'] ?? null) === 'markdown';
        });

        // Second call -> HTTP 500 failed
        $realFail = $this->postJson('/api/v1/alerts/test-dingtalk', [
            'alert_rule_id' => $realRuleId,
            'delivery_mode' => 'real',
        ], $adminHeaders);

        $realFail->assertStatus(200)
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.delivery_mode', 'real')
            ->assertJsonPath('data.delivery_status', 'failed')
            ->assertJsonPath('data.http_status', 500)
            ->assertJsonPath('data.alert_log.delivery_status', 'failed');

        $this->assertNotEmpty($realFail->json('data.error_message'));
        $this->assertStringNotContainsString($liveToken, (string) $realFail->getContent());
    }

    public function test_evaluate_burn_rate_circuit_breaker_queue_dispatch_cooldown_and_dry_run(): void
    {
        $adminHeaders = $this->authHeaders($this->acmeAdmin);

        $burnRule = AlertRule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-alert-rule-acme-burn-rate')
            ->firstOrFail();

        // Clear cooldown for deterministic evaluation
        $burnRule->forceFill(['last_triggered_at' => null, 'cooldown_minutes' => 60])->save();

        // Force CMP-ACME-1002 to over-burn relative to daily_budget = $10.00 (seeded spend is much higher)
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $cmp1002->forceFill(['daily_budget' => '10.00', 'status' => 'enabled'])->save();

        // 1. Dry-run evaluates and previews circuit breaker WITHOUT pausing campaign or creating alert_logs
        $logCountBeforeDry = AlertLog::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->count();

        $dryRes = $this->postJson('/api/v1/alerts/evaluate', [
            'alert_rule_id' => $burnRule->id,
            'dry_run' => true,
        ], $adminHeaders);

        $dryRes->assertStatus(200)
            ->assertJsonPath('data.evaluated_rules', 1)
            ->assertJsonPath('data.triggered_count', 1)
            ->assertJsonPath('data.circuit_breaker_count', 1)
            ->assertJsonPath('data.logs.0.circuit_breaker_applied', true);

        $this->assertSame('enabled', $cmp1002->fresh()?->status);
        $this->assertSame($logCountBeforeDry, AlertLog::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->count());

        // 2. Queue::fake() verifies SendAlertNotificationJob is pushed to 'alerts' queue
        Queue::fake();

        $queuedRes = $this->postJson('/api/v1/alerts/evaluate', [
            'alert_rule_id' => $burnRule->id,
            'dry_run' => false,
        ], $adminHeaders);

        $queuedRes->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 1)
            ->assertJsonPath('data.circuit_breaker_count', 1)
            ->assertJsonPath('data.logs.0.circuit_breaker_applied', true)
            ->assertJsonPath('data.logs.0.delivery_status', 'pending');

        $queuedLogId = (int) $queuedRes->json('data.logs.0.id');
        Queue::assertPushedOn('alerts', SendAlertNotificationJob::class, static fn (SendAlertNotificationJob $job): bool => $job->alertLogId === $queuedLogId);

        // Over-burning campaign is now paused and audit/annotation recorded
        $this->assertSame('paused', $cmp1002->fresh()?->status);

        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'automation')
                ->where('action', 'circuit_breaker_pause')
                ->where('actor_type', 'system')
                ->where('auditable_id', $cmp1002->id)
                ->exists(),
        );

        $this->assertTrue(
            AdEventAnnotation::withoutGlobalScopes()
                ->where('tenant_id', $this->acme->id)
                ->where('account_id', $this->acc1001->id)
                ->where('entity_type', 'campaign')
                ->where('entity_id', $cmp1002->id)
                ->where('event_type', 'rule_executed')
                ->exists(),
        );

        // 3. Re-evaluating within cooldown_minutes without force skips rule
        $cooldownRes = $this->postJson('/api/v1/alerts/evaluate', [
            'alert_rule_id' => $burnRule->id,
            'simulated_metrics' => ['burn_rate' => 145],
        ], $adminHeaders);

        $cooldownRes->assertStatus(200)
            ->assertJsonPath('data.evaluated_rules', 1)
            ->assertJsonPath('data.triggered_count', 0)
            ->assertJsonPath('data.skipped_cooldown_count', 1);

        // 4. With real sync queue (stop Queue::fake) and force: true -> job executes and sets mock_sent
        $this->app->forgetInstance('queue');
        Queue::swap(app('queue'));

        $cmp1002->forceFill(['status' => 'enabled'])->save();
        $forceRes = $this->postJson('/api/v1/alerts/evaluate', [
            'alert_rule_id' => $burnRule->id,
            'force' => true,
            'simulated_metrics' => ['burn_rate' => 155],
        ], $adminHeaders);

        $forceRes->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 1)
            ->assertJsonPath('data.logs.0.delivery_status', 'mock_sent')
            ->assertJsonPath('data.logs.0.circuit_breaker_applied', true);

        $this->assertSame('paused', $cmp1002->fresh()?->status);
    }

    public function test_cpc_spike_cvr_drop_api_failure_bcmath_evaluation_and_artisan_command(): void
    {
        $adminHeaders = $this->authHeaders($this->acmeAdmin);

        $cpcRule = AlertRule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-alert-rule-acme-cpc-spike')
            ->firstOrFail();

        $cvrRule = AlertRule::query()->create([
            'tenant_id' => $this->acme->id,
            'ad_account_id' => $this->acc1001->id,
            'name' => 'US Home 3P CVR Drop Rule',
            'metric_type' => 'cvr_drop',
            'severity' => 'warning',
            'threshold_value' => '30.0000',
            'comparison_window_hours' => 24,
            'auto_circuit_break' => false,
            'channel' => 'dingtalk',
            'delivery_mode' => 'mock',
            'cooldown_minutes' => 60,
            'is_enabled' => true,
        ]);

        $apiRule = AlertRule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-alert-rule-acme-api-failure')
            ->firstOrFail();

        // Insert a spike/drop day (2026-12-07) after seeded 2026-12-06 so DB CPC spikes & CVR drops
        AdDailyMetric::query()->create([
            'tenant_id' => $this->acme->id,
            'platform_id' => $this->acc1001->platform_id,
            'account_id' => $this->acc1001->id,
            'metric_date' => '2026-12-07',
            'entity_type' => 'account',
            'entity_id' => $this->acc1001->id,
            'currency' => 'USD',
            'impressions' => 1000,
            'clicks' => 100,
            'spend' => '950.00', // CPC = $9.50 vs baseline ~$0.80 -> >> +35%
            'advertised_sales_3d' => '15.00',
            'other_sales_3d' => '0.00',
            'sales_3d' => '15.00',
            'orders_3d' => 1,
            'units_3d' => 1,
            'advertised_sales_14d' => '15.00',
            'other_sales_14d' => '0.00',
            'sales_14d' => '15.00',
            'orders_14d' => 1, // CVR = 1.00% vs baseline ~10% -> >> 30% drop
            'units_14d' => 1,
            'advertised_sales_30d' => '15.00',
            'other_sales_30d' => '0.00',
            'sales_30d' => '15.00',
            'orders_30d' => 1,
            'units_30d' => 1,
        ]);

        // Evaluate CPC spike from DB metrics
        $cpcRes = $this->postJson('/api/v1/alerts/evaluate', [
            'alert_rule_id' => $cpcRule->id,
            'force' => true,
        ], $adminHeaders);

        $cpcRes->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 1)
            ->assertJsonPath('data.logs.0.metric_type', 'cpc_spike')
            ->assertJsonPath('data.logs.0.delivery_status', 'mock_sent');
        $this->assertGreaterThanOrEqual(35.0, (float) $cpcRes->json('data.logs.0.metric_snapshot.observed_value'));

        // Evaluate CVR drop from DB metrics
        $cvrRes = $this->postJson('/api/v1/alerts/evaluate', [
            'alert_rule_id' => $cvrRule->id,
            'force' => true,
        ], $adminHeaders);

        $cvrRes->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 1)
            ->assertJsonPath('data.logs.0.metric_type', 'cvr_drop')
            ->assertJsonPath('data.logs.0.delivery_status', 'mock_sent');
        $this->assertGreaterThanOrEqual(30.0, (float) $cvrRes->json('data.logs.0.metric_snapshot.observed_value'));

        // Insert 3 failed AuditLogs within comparison_window_hours to trigger api_failure rule (threshold 3)
        for ($i = 0; $i < 3; $i++) {
            AuditLog::query()->create([
                'tenant_id' => $this->acme->id,
                'actor_type' => 'system',
                'actor_name' => 'System',
                'module' => 'ads',
                'action' => 'sync_campaign',
                'auditable_type' => AdCampaign::class,
                'auditable_id' => 1,
                'execution_status' => 'failed',
                'error_message' => 'Simulated API timeout',
                'created_at' => Carbon::now('UTC'),
            ]);
        }

        $apiRes = $this->postJson('/api/v1/alerts/evaluate', [
            'alert_rule_id' => $apiRule->id,
            'force' => true,
        ], $adminHeaders);

        $apiRes->assertStatus(200)
            ->assertJsonPath('data.triggered_count', 1)
            ->assertJsonPath('data.logs.0.metric_type', 'api_failure')
            ->assertJsonPath('data.logs.0.delivery_status', 'mock_sent');
        $this->assertGreaterThanOrEqual(3, (int) $apiRes->json('data.logs.0.metric_snapshot.failed_audit_logs_count'));

        // Artisan alerts:evaluate command
        $exitDry = Artisan::call('alerts:evaluate', [
            '--tenant' => 'acme_global',
            '--dry-run' => true,
        ]);
        $this->assertSame(0, $exitDry);

        $exitReal = Artisan::call('alerts:evaluate', [
            '--tenant' => (string) $this->acme->id,
        ]);
        $this->assertSame(0, $exitReal);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user, ?int $tenantId = null): array
    {
        $this->app['auth']->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[$user->id])) {
            $this->tokenCache[$user->id] = $user->createToken('alerts-feature-test')->plainTextToken;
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
