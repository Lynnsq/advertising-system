<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\AdPlatform\WalmartConnectMockAdapter;
use App\Domain\Ads\AdEntityMutationService;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdEventAnnotation;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\AuditLog;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\AdPlatformSeeder;
use Database\Seeders\ExchangeRateAndDictionarySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantAndOrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WalmartAdapterAndInlineSyncTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private User $acmeAdmin;

    private User $acmeOperator;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

    private AdCampaign $campaign1001;

    private AdCampaign $campaign1002;

    private AdKeyword $keyword1001;

    /**
     * @var array<int, string>
     */
    private array $tokenCache = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            AdPlatformSeeder::class,
            TenantAndOrganizationSeeder::class,
            ExchangeRateAndDictionarySeeder::class,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();

        config()->set('ad_platform.retry_backoff_ms', [1, 2, 4]);
        config()->set('ad_platform.rate_limit.max_requests_per_second', 10);
        config()->set('ad_platform.rate_limit.window_ms', 1000);

        $this->acme = Tenant::query()->where('code', 'acme_global')->firstOrFail();
        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();

        $this->campaign1001 = AdCampaign::withoutGlobalScopes()->create([
            'tenant_id' => $this->acme->id,
            'platform_id' => $this->acc1001->platform_id,
            'ad_account_id' => $this->acc1001->id,
            'external_id' => 'CMP-SYNC-1001',
            'name' => 'Inline Sync Test Campaign 1001',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'manual',
            'status' => 'enabled',
            'daily_budget' => '120.00',
            'total_budget' => '2400.00',
            'budget_rollover' => false,
            'start_date' => '2026-12-01',
            'sync_state' => 'synced',
        ]);

        $adGroup1001 = AdGroup::withoutGlobalScopes()->create([
            'tenant_id' => $this->acme->id,
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => $this->campaign1001->id,
            'external_id' => 'AG-SYNC-1001',
            'name' => 'Inline Sync AdGroup 1001',
            'status' => 'enabled',
            'default_bid' => '1.0000',
            'sync_state' => 'synced',
        ]);

        $this->keyword1001 = AdKeyword::withoutGlobalScopes()->create([
            'tenant_id' => $this->acme->id,
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => $this->campaign1001->id,
            'ad_group_id' => $adGroup1001->id,
            'external_id' => 'KW-SYNC-1001',
            'keyword_text' => 'ergonomic foam pillow',
            'match_type' => 'exact',
            'bid' => '1.2500',
            'status' => 'enabled',
            'sync_state' => 'synced',
        ]);

        $this->campaign1002 = AdCampaign::withoutGlobalScopes()->create([
            'tenant_id' => $this->acme->id,
            'platform_id' => $this->acc1002->platform_id,
            'ad_account_id' => $this->acc1002->id,
            'external_id' => 'CMP-SYNC-1002',
            'name' => 'Inline Sync Test Campaign 1002',
            'campaign_type' => 'sponsored_products',
            'targeting_type' => 'manual',
            'status' => 'enabled',
            'daily_budget' => '200.00',
            'total_budget' => '4000.00',
            'budget_rollover' => false,
            'start_date' => '2026-12-01',
            'sync_state' => 'synced',
        ]);

        $this->resetRateLimiters();
    }

    protected function tearDown(): void
    {
        $this->resetRateLimiters();

        parent::tearDown();
    }

    public function test_real_redis_sliding_window_rate_limit_exceeded_returns_42901_and_marks_entity_failed(): void
    {
        // Confirm real Redis server is reachable for AccountRateLimiter
        $this->assertNotFalse(Redis::ping());

        config()->set('ad_platform.rate_limit.max_requests_per_second', 2);
        config()->set('ad_platform.rate_limit.window_ms', 5000);
        config()->set('ad_platform.retry_backoff_ms', [1, 2, 4]);

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        $redisKey = $limiter->keyForAccount((int) $this->acc1001->id);
        $opHeaders = $this->authHeaders($this->acmeOperator);

        // Request 1 & 2 consume the 2 sliding-window slots on WM-ACC-1001
        $this->patchJson("/api/v1/ads/campaigns/{$this->campaign1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '135.00',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.sync_state', 'synced');

        $this->patchJson("/api/v1/ads/keywords/{$this->keyword1001->id}/inline", [
            'field' => 'bid',
            'value' => '1.3500',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders)->assertStatus(200)->assertJsonPath('data.sync_state', 'synced');

        $this->assertSame(2, (int) Redis::zcard($redisKey));

        // Request 3 hits real Redis sliding-window limit after exhausting [1, 2, 4]ms retries
        $rateLimitedResp = $this->patchJson("/api/v1/ads/campaigns/{$this->campaign1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '165.00',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);

        $rateLimitedResp->assertStatus(429)
            ->assertJsonPath('code', ApiResponse::CODE_RATE_LIMITED)
            ->assertJsonPath('data.daily_budget', '165.00')
            ->assertJsonPath('data.sync_state', 'failed');
        $this->assertNotEmpty($rateLimitedResp->json('data.sync_error'));

        $freshCampaign = $this->campaign1001->fresh();
        $this->assertNotNull($freshCampaign);
        $this->assertSame('165.00', (string) $freshCampaign->daily_budget);
        $this->assertSame('failed', $freshCampaign->sync_state);
        $this->assertNotEmpty($freshCampaign->sync_error);

        $this->assertTrue(AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('module', 'ads')
            ->where('action', 'inline_update_campaign_daily_budget')
            ->where('auditable_id', $this->campaign1001->id)
            ->where('execution_status', 'failed')
            ->exists());

        // Separate account WM-ACC-1002 has an independent Redis rate-limit bucket
        $this->patchJson("/api/v1/ads/campaigns/{$this->campaign1002->id}/inline", [
            'field' => 'daily_budget',
            'value' => '210.00',
            'idempotency_key' => (string) Str::uuid(),
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(200)->assertJsonPath('data.sync_state', 'synced');

        // Resetting the bucket lets retry-sync succeed cleanly
        $limiter->reset((int) $this->acc1001->id);
        $this->postJson("/api/v1/ads/campaigns/{$this->campaign1001->id}/retry-sync", [], $this->authHeaders($this->acmeOperator))
            ->assertStatus(200)
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.sync_error', null);
    }

    public function test_transient_once_fault_recovers_via_exponential_backoff_retry(): void
    {
        config()->set('ad_platform.retry_backoff_ms', [1, 2, 4]);

        /** @var WalmartConnectMockAdapter $adapter */
        $adapter = app(WalmartConnectMockAdapter::class);
        $syncResult = $adapter->syncEntity(
            entityType: 'keyword',
            adAccountId: (int) $this->acc1001->id,
            payload: ['id' => $this->keyword1001->id, 'bid' => '1.4000'],
            idempotencyKey: (string) Str::uuid(),
            options: ['fault' => 'transient_once'],
        );

        $this->assertTrue($syncResult->success);
        $this->assertFalse($syncResult->replayed);
        $this->assertSame(2, $syncResult->attempts);
        $this->assertGreaterThanOrEqual(1, $syncResult->latencyMs);

        // End-to-end HTTP inline update with X-Mock-Fault: transient_once recovers to synced
        $opHeaders = $this->authHeaders($this->acmeOperator);
        $resp = $this->patchJson("/api/v1/ads/keywords/{$this->keyword1001->id}/inline", [
            'field' => 'bid',
            'value' => '1.4500',
            'idempotency_key' => (string) Str::uuid(),
        ], [
            ...$opHeaders,
            'X-Mock-Fault' => 'transient_once',
        ]);

        $resp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.bid', '1.4500')
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.sync_error', null);

        $traceId = (string) $resp->headers->get('X-Trace-Id');
        $audit = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('trace_id', $traceId)
            ->where('action', 'inline_update_keyword_bid')
            ->first();

        $this->assertInstanceOf(AuditLog::class, $audit);
        $this->assertSame('success', $audit->execution_status);
        $this->assertGreaterThanOrEqual(1, (int) $audit->api_latency_ms);
    }

    public function test_reject_fault_persists_failed_state_and_retry_sync_recovers_to_synced(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        $rejectResp = $this->patchJson("/api/v1/ads/keywords/{$this->keyword1001->id}/inline", [
            'field' => 'bid',
            'value' => '1.7500',
            'idempotency_key' => (string) Str::uuid(),
        ], [
            ...$opHeaders,
            'X-Mock-Fault' => 'reject',
        ]);

        $rejectResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.bid', '1.7500')
            ->assertJsonPath('data.sync_state', 'failed');
        $this->assertStringContainsString('rejected', strtolower((string) $rejectResp->json('data.sync_error')));

        $failedKw = $this->keyword1001->fresh();
        $this->assertNotNull($failedKw);
        $this->assertSame('1.7500', (string) $failedKw->bid);
        $this->assertSame('failed', $failedKw->sync_state);
        $this->assertNotNull($failedKw->sync_error);

        $this->assertTrue(AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('module', 'ads')
            ->where('action', 'inline_update_keyword_bid')
            ->where('auditable_id', $this->keyword1001->id)
            ->where('execution_status', 'failed')
            ->exists());

        // Retry sync without fault transitions failed -> synced and clears sync_error
        $retryResp = $this->postJson("/api/v1/ads/keywords/{$this->keyword1001->id}/retry-sync", [], $opHeaders);
        $retryResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.bid', '1.7500')
            ->assertJsonPath('data.sync_state', 'synced')
            ->assertJsonPath('data.sync_error', null);

        $syncedKw = $this->keyword1001->fresh();
        $this->assertNotNull($syncedKw);
        $this->assertSame('synced', $syncedKw->sync_state);
        $this->assertNull($syncedKw->sync_error);

        $this->assertTrue(AdEventAnnotation::withoutGlobalScopes()
            ->where('account_id', $this->acc1001->id)
            ->where('entity_type', 'keyword')
            ->where('entity_id', $this->keyword1001->id)
            ->where('event_type', 'external_sync')
            ->exists());
    }

    public function test_idempotency_key_replay_and_concurrent_cache_lock_returns_40901(): void
    {
        config()->set('ad_platform.rate_limit.max_requests_per_second', 1);
        config()->set('ad_platform.rate_limit.window_ms', 5000);
        config()->set('ad_platform.retry_backoff_ms', [1, 2, 4]);

        /** @var WalmartConnectMockAdapter $adapter */
        $adapter = app(WalmartConnectMockAdapter::class);
        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);

        // Direct adapter replay verification
        $directKey = 'adapter-replay-'.Str::uuid();
        $first = $adapter->syncEntity('campaign', (int) $this->acc1001->id, ['id' => $this->campaign1001->id], $directKey);
        $second = $adapter->syncEntity('campaign', (int) $this->acc1001->id, ['id' => $this->campaign1001->id], $directKey);

        $this->assertFalse($first->replayed);
        $this->assertTrue($second->replayed);
        $this->assertSame($first->externalId, $second->externalId);

        // Reset Redis limiter: now allow max 1 request in 5s window and test HTTP + Service replay
        $limiter->reset((int) $this->acc1001->id);
        $opHeaders = $this->authHeaders($this->acmeOperator);
        $httpReplayKey = 'http-replay-'.Str::uuid();

        $firstHttp = $this->patchJson("/api/v1/ads/keywords/{$this->keyword1001->id}/inline", [
            'field' => 'bid',
            'value' => '1.8800',
        ], [
            ...$opHeaders,
            'X-Idempotency-Key' => $httpReplayKey,
        ]);
        $firstHttp->assertStatus(200)
            ->assertJsonPath('data.bid', '1.8800')
            ->assertJsonPath('data.sync_state', 'synced');

        $annotationCountAfterFirst = AdEventAnnotation::withoutGlobalScopes()
            ->where('account_id', $this->acc1001->id)
            ->where('entity_type', 'keyword')
            ->where('entity_id', $this->keyword1001->id)
            ->count();
        $this->assertSame(1, $annotationCountAfterFirst);

        // Second HTTP call with same X-Idempotency-Key succeeds despite 1 req / 5s limit & creates no duplicate annotation
        $secondHttp = $this->patchJson("/api/v1/ads/keywords/{$this->keyword1001->id}/inline", [
            'field' => 'bid',
            'value' => '1.8800',
        ], [
            ...$opHeaders,
            'X-Idempotency-Key' => $httpReplayKey,
        ]);
        $secondHttp->assertStatus(200)
            ->assertJsonPath('data.bid', '1.8800')
            ->assertJsonPath('data.sync_state', 'synced');

        $this->assertSame(1, (int) Redis::zcard($limiter->keyForAccount((int) $this->acc1001->id)));
        $this->assertSame(
            1,
            AdEventAnnotation::withoutGlobalScopes()
                ->where('account_id', $this->acc1001->id)
                ->where('entity_type', 'keyword')
                ->where('entity_id', $this->keyword1001->id)
                ->count(),
        );

        // Service-level check confirms sync_result->replayed === true
        /** @var AdEntityMutationService $mutationService */
        $mutationService = app(AdEntityMutationService::class);
        $serviceReplay = app(TenantContext::class)->runInTenant(
            (int) $this->acme->id,
            fn (): array => $mutationService->inlineUpdate(
                entity: $this->keyword1001->fresh() ?? $this->keyword1001,
                adAccountId: (int) $this->acc1001->id,
                entityType: 'keyword',
                attributesToSave: ['bid' => '1.8800'],
                idempotencyKey: $httpReplayKey,
            ),
        );
        $this->assertNotNull($serviceReplay['sync_result']);
        $this->assertTrue($serviceReplay['sync_result']->replayed);

        // Concurrent Cache::lock contention returns 40901
        $conflictKey = 'concurrent-lock-'.Str::uuid();
        $lockKey = "ad_platform:idem_lock:{$this->acc1001->id}:{$conflictKey}";
        $lock = Cache::lock($lockKey, 10);
        $this->assertTrue($lock->get());

        try {
            $conflictResp = $this->patchJson("/api/v1/ads/campaigns/{$this->campaign1001->id}/inline", [
                'field' => 'daily_budget',
                'value' => '175.00',
            ], [
                ...$opHeaders,
                'X-Idempotency-Key' => $conflictKey,
            ]);

            $conflictResp->assertStatus(409)
                ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);
        } finally {
            $lock->release();
        }
    }

    public function test_inline_bid_and_budget_edits_create_audit_logs_and_event_annotations(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        // 1. Campaign inline daily_budget edit
        $budgetResp = $this->patchJson("/api/v1/ads/campaigns/{$this->campaign1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '150.00',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);
        $budgetResp->assertStatus(200)
            ->assertJsonPath('data.daily_budget', '150.00')
            ->assertJsonPath('data.sync_state', 'synced');

        $budgetAudit = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('module', 'ads')
            ->where('action', 'inline_update_campaign_daily_budget')
            ->where('auditable_type', AdCampaign::class)
            ->where('auditable_id', $this->campaign1001->id)
            ->latest('id')
            ->first();

        $this->assertInstanceOf(AuditLog::class, $budgetAudit);
        $this->assertSame('success', $budgetAudit->execution_status);
        $this->assertIsInt($budgetAudit->api_latency_ms);
        $this->assertGreaterThanOrEqual(1, $budgetAudit->api_latency_ms);
        $this->assertSame('120.00', $budgetAudit->before_snapshot['daily_budget'] ?? null);
        $this->assertSame('150.00', $budgetAudit->after_snapshot['daily_budget'] ?? null);
        $this->assertSame('120.00', $budgetAudit->diff['daily_budget']['before'] ?? null);
        $this->assertSame('150.00', $budgetAudit->diff['daily_budget']['after'] ?? null);

        $budgetAnno = AdEventAnnotation::withoutGlobalScopes()
            ->where('account_id', $this->acc1001->id)
            ->where('entity_type', 'campaign')
            ->where('entity_id', $this->campaign1001->id)
            ->where('event_type', 'budget_change')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(AdEventAnnotation::class, $budgetAnno);
        $this->assertSame('120.00', $budgetAnno->detail['before']['daily_budget'] ?? null);
        $this->assertSame('150.00', $budgetAnno->detail['after']['daily_budget'] ?? null);

        // 2. Keyword inline bid edit
        $bidResp = $this->patchJson("/api/v1/ads/keywords/{$this->keyword1001->id}/inline", [
            'field' => 'bid',
            'value' => '1.6000',
            'idempotency_key' => (string) Str::uuid(),
        ], $opHeaders);
        $bidResp->assertStatus(200)
            ->assertJsonPath('data.bid', '1.6000')
            ->assertJsonPath('data.sync_state', 'synced');

        $bidAudit = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('module', 'ads')
            ->where('action', 'inline_update_keyword_bid')
            ->where('auditable_type', AdKeyword::class)
            ->where('auditable_id', $this->keyword1001->id)
            ->latest('id')
            ->first();

        $this->assertInstanceOf(AuditLog::class, $bidAudit);
        $this->assertSame('success', $bidAudit->execution_status);
        $this->assertIsInt($bidAudit->api_latency_ms);
        $this->assertGreaterThanOrEqual(1, $bidAudit->api_latency_ms);
        $this->assertSame('1.2500', $bidAudit->before_snapshot['bid'] ?? null);
        $this->assertSame('1.6000', $bidAudit->after_snapshot['bid'] ?? null);
        $this->assertSame('1.2500', $bidAudit->diff['bid']['before'] ?? null);
        $this->assertSame('1.6000', $bidAudit->diff['bid']['after'] ?? null);

        $bidAnno = AdEventAnnotation::withoutGlobalScopes()
            ->where('account_id', $this->acc1001->id)
            ->where('entity_type', 'keyword')
            ->where('entity_id', $this->keyword1001->id)
            ->where('event_type', 'manual_bid_change')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(AdEventAnnotation::class, $bidAnno);
        $this->assertSame('1.2500', $bidAnno->detail['before']['bid'] ?? null);
        $this->assertSame('1.6000', $bidAnno->detail['after']['bid'] ?? null);
    }

    private function resetRateLimiters(): void
    {
        if (! app()->bound(AccountRateLimiter::class)) {
            return;
        }

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);

        if (isset($this->acc1001)) {
            $limiter->reset((int) $this->acc1001->id);
        }
        if (isset($this->acc1002)) {
            $limiter->reset((int) $this->acc1002->id);
        }
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('walmart-adapter-sync-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }
}
