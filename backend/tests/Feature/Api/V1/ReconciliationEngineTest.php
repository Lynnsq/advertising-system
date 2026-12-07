<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Reconciliation\ReconciliationService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\RunReconciliationJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\AsyncTask;
use App\Models\AuditLog;
use App\Models\DssLineItem;
use App\Models\ReconciliationLog;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ReconciliationEngineTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private AdAccount $acc1001;

    private AdAccount $acc1003;

    private AdAccount $novaAcc2001;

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

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();
        $this->novaAcc2001 = AdAccount::withoutGlobalScopes()->where('external_id', 'NOVA-ACC-2001')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach (AdAccount::withoutGlobalScopes()->pluck('id') as $accountId) {
            $limiter->reset((int) $accountId);
        }
    }

    public function test_incremental_and_full_reconciliation_overwrites_entities_records_conflicts_audit_annotations_and_clears_on_inline_edit(): void
    {
        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $ag1001A = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1001A')->firstOrFail();
        $kw01 = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-01')->firstOrFail();
        $dli01 = DssLineItem::withoutGlobalScopes()->where('external_id', 'DLI-ACME-01')->firstOrFail();

        $newerExtTs = Carbon::now('UTC')->addMinutes(5)->toIso8601ZuluString();

        // 1. Run incremental reconciliation with simulated Walmart Ad Center changes across all 4 entity types
        $runResp = $this->postAs($this->acmeOperator, '/api/v1/reconciliation/run', [
            'sync_mode' => 'incremental',
            'ad_account_id' => $this->acc1001->id,
            'simulated_changes' => [
                [
                    'entity_type' => 'campaign',
                    'entity_id' => $cmp1001->id,
                    'external_id' => $cmp1001->external_id,
                    'changes' => [
                        'daily_budget' => '145.50',
                        'status' => 'paused',
                    ],
                    'external_updated_at' => $newerExtTs,
                ],
                [
                    'entity_type' => 'ad_group',
                    'entity_id' => $ag1001A->id,
                    'external_id' => $ag1001A->external_id,
                    'changes' => [
                        'default_bid' => '0.9200',
                    ],
                    'external_updated_at' => $newerExtTs,
                ],
                [
                    'entity_type' => 'keyword',
                    'entity_id' => $kw01->id,
                    'external_id' => $kw01->external_id,
                    'changes' => [
                        'bid' => '1.6800',
                    ],
                    'external_updated_at' => $newerExtTs,
                ],
                [
                    'entity_type' => 'dss_line_item',
                    'entity_id' => $dli01->id,
                    'external_id' => $dli01->external_id,
                    'changes' => [
                        'cpm_bid' => '9.1250',
                        'status' => 'paused',
                    ],
                    'external_updated_at' => $newerExtTs,
                ],
            ],
        ]);

        $runResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.mode', 'sync')
            ->assertJsonPath('data.summary.accounts_count', 1)
            ->assertJsonPath('data.summary.external_changes_count', 4)
            ->assertJsonPath('data.summary.overwritten_count', 4);

        $logId = (int) $runResp->json('data.logs.0.id');
        $this->assertGreaterThan(0, $logId);
        $this->assertSame('completed', $runResp->json('data.logs.0.status'));
        $this->assertSame('incremental', $runResp->json('data.logs.0.sync_mode'));

        // Verify reconciliation_logs persisted with detailed conflicts diff array
        $log = ReconciliationLog::withoutGlobalScopes()->findOrFail($logId);
        $this->assertSame(4, (int) $log->external_changes_count);
        $this->assertSame(4, (int) $log->overwritten_count);
        $conflicts = (array) $log->conflicts;
        $this->assertCount(6, $conflicts); // 2 campaign + 1 ad_group + 1 keyword + 2 dss_line_item fields

        $cmpBudgetConflict = collect($conflicts)->first(
            static fn (array $c): bool => ($c['entity_type'] ?? null) === 'campaign' && ($c['field'] ?? null) === 'daily_budget',
        );
        $this->assertNotNull($cmpBudgetConflict);
        $this->assertSame('120.00', $cmpBudgetConflict['local_value']);
        $this->assertSame('145.50', $cmpBudgetConflict['external_value']);
        $this->assertSame('external_overwrote_local', $cmpBudgetConflict['resolution']);

        // Verify local DB entities overwritten and external_updated_at updated
        $cmpFresh = $cmp1001->fresh();
        $agFresh = $ag1001A->fresh();
        $kwFresh = $kw01->fresh();
        $dliFresh = $dli01->fresh();

        $this->assertSame('145.50', (string) $cmpFresh?->daily_budget);
        $this->assertSame('paused', $cmpFresh?->status);
        $this->assertNotNull($cmpFresh?->external_updated_at);
        $this->assertSame('0.9200', (string) $agFresh?->default_bid);
        $this->assertSame('1.6800', (string) $kwFresh?->bid);
        $this->assertSame('9.1250', (string) $dliFresh?->cpm_bid);
        $this->assertSame('paused', $dliFresh?->status);

        // Verify externally_modified: true + external_change_summary visible on all 4 listing APIs
        $cmpList = $this->getAs($this->acmeOperator, "/api/v1/ads/campaigns?ad_account_id={$this->acc1001->id}&externally_modified=1")->assertStatus(200);
        $cmpApiItem = collect((array) $cmpList->json('data.items'))->firstWhere('id', $cmp1001->id);
        $this->assertNotNull($cmpApiItem);
        $this->assertTrue((bool) $cmpApiItem['externally_modified']);
        $this->assertSame('145.50', $cmpApiItem['external_change_summary']['after']['daily_budget'] ?? null);

        $agList = $this->getAs($this->acmeOperator, "/api/v1/ads/ad-groups?ad_account_id={$this->acc1001->id}")->assertStatus(200);
        $agApiItem = collect((array) $agList->json('data.items'))->firstWhere('id', $ag1001A->id);
        $this->assertNotNull($agApiItem);
        $this->assertTrue((bool) $agApiItem['externally_modified']);
        $this->assertSame('0.9200', $agApiItem['external_change_summary']['after']['default_bid'] ?? null);
        $this->assertSame($newerExtTs, $agApiItem['external_updated_at']);

        $kwList = $this->getAs($this->acmeOperator, "/api/v1/ads/keywords?ad_account_id={$this->acc1001->id}")->assertStatus(200);
        $kwApiItem = collect((array) $kwList->json('data.items'))->firstWhere('id', $kw01->id);
        $this->assertNotNull($kwApiItem);
        $this->assertTrue((bool) $kwApiItem['externally_modified']);
        $this->assertSame('1.6800', $kwApiItem['external_change_summary']['after']['bid'] ?? null);
        $this->assertSame($newerExtTs, $kwApiItem['external_updated_at']);

        $dliList = $this->getAs($this->acmeOperator, "/api/v1/ads/dss/line-items?ad_account_id={$this->acc1001->id}&externally_modified=1")->assertStatus(200);
        $dliApiItem = collect((array) $dliList->json('data.items'))->firstWhere('id', $dli01->id);
        $this->assertNotNull($dliApiItem);
        $this->assertTrue((bool) $dliApiItem['externally_modified']);
        $this->assertSame('9.1250', $dliApiItem['external_change_summary']['after']['cpm_bid'] ?? null);

        // Verify audit_logs (actor_type = 'external_sync') & ad_event_annotations (event_type = 'external_sync')
        foreach ([AdCampaign::class => $cmp1001->id, AdGroup::class => $ag1001A->id, AdKeyword::class => $kw01->id, DssLineItem::class => $dli01->id] as $cls => $eid) {
            $this->assertTrue(AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'reconciliation')
                ->where('actor_type', 'external_sync')
                ->where('auditable_type', $cls)
                ->where('auditable_id', $eid)
                ->where('execution_status', 'success')
                ->exists());
        }

        $laDate = Carbon::now($this->acc1001->timezone ?: 'America/Los_Angeles')->format('Y-m-d');
        $utcDate = Carbon::now('UTC')->format('Y-m-d');
        $fromDate = min('2026-12-01', $laDate, $utcDate);
        $toDate = max($laDate, $utcDate);
        $trendsResp = $this->getAs(
            $this->acmeAdmin,
            "/api/v1/dashboard/trends?date_from={$fromDate}&date_to={$toDate}&granularity=day&event_types=external_sync",
        )->assertStatus(200);

        $syncAnnotations = (array) $trendsResp->json('data.annotations');
        $annotatedPairs = array_map(
            static fn (array $a): string => "{$a['entity_type']}:{$a['entity_id']}:{$a['event_type']}",
            $syncAnnotations,
        );
        $this->assertContains("campaign:{$cmp1001->id}:external_sync", $annotatedPairs);
        $this->assertContains("ad_group:{$ag1001A->id}:external_sync", $annotatedPairs);
        $this->assertContains("keyword:{$kw01->id}:external_sync", $annotatedPairs);
        $this->assertContains("dss_line_item:{$dli01->id}:external_sync", $annotatedPairs);

        // 2. Older external_updated_at does NOT overwrite newer local state in incremental mode!
        $staleExtTs = Carbon::parse($newerExtTs, 'UTC')->subHours(2)->toIso8601ZuluString();
        $staleResp = $this->postAs($this->acmeOperator, '/api/v1/reconciliation/run', [
            'sync_mode' => 'incremental',
            'ad_account_id' => $this->acc1001->id,
            'simulated_changes' => [
                [
                    'entity_type' => 'campaign',
                    'entity_id' => $cmp1001->id,
                    'changes' => ['daily_budget' => '111.11'],
                    'external_updated_at' => $staleExtTs,
                ],
                [
                    'entity_type' => 'dss_line_item',
                    'entity_id' => $dli01->id,
                    'changes' => ['cpm_bid' => '4.4400'],
                    'external_updated_at' => $staleExtTs,
                ],
            ],
        ])->assertStatus(200);

        $staleResp
            ->assertJsonPath('data.summary.external_changes_count', 2)
            ->assertJsonPath('data.summary.overwritten_count', 0)
            ->assertJsonPath('data.logs.0.conflicts', []);

        $this->assertSame('145.50', (string) $cmp1001->fresh()?->daily_budget);
        $this->assertSame('9.1250', (string) $dli01->fresh()?->cpm_bid);

        // 3. Full mode (single account -> sync) pulls default mock changes & overwrites
        $fullResp = $this->postAs($this->acmeAdmin, '/api/v1/reconciliation/run', [
            'sync_mode' => 'full',
            'ad_account_id' => $this->acc1003->id,
        ])->assertStatus(200);

        $fullResp
            ->assertJsonPath('data.mode', 'sync')
            ->assertJsonPath('data.logs.0.sync_mode', 'full')
            ->assertJsonPath('data.logs.0.status', 'completed');
        $this->assertGreaterThan(0, (int) $fullResp->json('data.summary.external_changes_count'));
        $this->assertGreaterThan(0, (int) $fullResp->json('data.summary.overwritten_count'));

        // 4. Local inline edit clears externally_modified back to false while preserving external_change_summary
        $inlineEditCmp = $this->patchAs($this->acmeOperator, "/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'status',
            'value' => 'enabled',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200);

        $inlineEditCmp
            ->assertJsonPath('data.status', 'enabled')
            ->assertJsonPath('data.externally_modified', false);
        $this->assertNotNull($inlineEditCmp->json('data.external_change_summary'));

        $inlineEditDli = $this->patchAs($this->acmeOperator, "/api/v1/ads/dss/line-items/{$dli01->id}/inline", [
            'field' => 'cpm_bid',
            'value' => '9.2500',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200);

        $inlineEditDli
            ->assertJsonPath('data.cpm_bid', '9.2500')
            ->assertJsonPath('data.externally_modified', false);
    }

    public function test_async_reconciliation_dispatches_sync_queue_job_and_completes_task(): void
    {
        Queue::fake();

        $idemKey = 'recon-async-'.Str::uuid();

        $asyncResp = $this->postAs($this->acmeAdmin, '/api/v1/reconciliation/run', [
            'sync_mode' => 'full',
            'ad_account_id' => $this->acc1001->id,
            'async' => true,
        ], [
            'X-Idempotency-Key' => $idemKey,
        ]);

        $asyncResp->assertStatus(202)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.mode', 'async')
            ->assertJsonPath('data.task.task_type', 'reconciliation')
            ->assertJsonPath('data.task.status', 'pending');

        $taskId = (int) $asyncResp->json('data.task_id');
        $this->assertGreaterThan(0, $taskId);

        Queue::assertPushedOn(
            'sync',
            RunReconciliationJob::class,
            static fn (RunReconciliationJob $job): bool => $job->taskId === $taskId,
        );

        // Identical idempotency key deduplicates without dispatching second job
        $this->postAs($this->acmeAdmin, '/api/v1/reconciliation/run', [
            'sync_mode' => 'full',
            'ad_account_id' => $this->acc1001->id,
            'async' => true,
        ], [
            'X-Idempotency-Key' => $idemKey,
        ])->assertStatus(202)->assertJsonPath('data.task_id', $taskId);
        Queue::assertPushed(RunReconciliationJob::class, 1);

        $logsBefore = ReconciliationLog::withoutGlobalScopes()->where('ad_account_id', $this->acc1001->id)->count();

        // Execute queued job synchronously
        (new RunReconciliationJob($taskId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(ReconciliationService::class),
        );

        $task = AsyncTask::withoutGlobalScopes()->findOrFail($taskId);
        $this->assertSame('completed', $task->status);
        $this->assertSame(100, (int) $task->progress);
        $this->assertSame(1, (int) $task->processed_rows);
        $this->assertCount(1, (array) ($task->result_summary['log_ids'] ?? []));

        $logsAfter = ReconciliationLog::withoutGlobalScopes()->where('ad_account_id', $this->acc1001->id)->count();
        $this->assertSame($logsBefore + 1, $logsAfter);
    }

    public function test_artisan_reconciliation_command_and_tenant_and_data_scope_isolation(): void
    {
        $beforeCount = ReconciliationLog::withoutGlobalScopes()->count();

        $this->artisan('reconciliation:run', ['--mode' => 'incremental'])
            ->assertExitCode(0);

        // 6 active accounts across Acme (4) + Nova (2)
        $afterCount = ReconciliationLog::withoutGlobalScopes()->count();
        $this->assertSame($beforeCount + 6, $afterCount);

        $acc1003Log = ReconciliationLog::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('ad_account_id', $this->acc1003->id)
            ->firstOrFail();
        $novaLog = ReconciliationLog::withoutGlobalScopes()
            ->where('tenant_id', $this->nova->id)
            ->firstOrFail();

        // Operator (scoped to WM-ACC-1001) sees only WM-ACC-1001 logs
        $opLogsResp = $this->getAs($this->acmeOperator, '/api/v1/reconciliation/logs?per_page=50')->assertStatus(200);
        foreach ((array) $opLogsResp->json('data.items') as $item) {
            $this->assertSame($this->acc1001->id, (int) $item['ad_account_id']);
        }

        // Operator blocked from WM-ACC-1003 log and running on WM-ACC-1003 -> 40301
        $this->getAs($this->acmeOperator, "/api/v1/reconciliation/logs/{$acc1003Log->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->postAs($this->acmeOperator, '/api/v1/reconciliation/run', [
            'sync_mode' => 'incremental',
            'ad_account_id' => $this->acc1003->id,
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Analyst can list logs (200) but cannot trigger reconciliation run (40301)
        $this->getAs($this->acmeAnalyst, '/api/v1/reconciliation/logs')->assertStatus(200);
        $this->postAs($this->acmeAnalyst, '/api/v1/reconciliation/run', [
            'sync_mode' => 'incremental',
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Cross-tenant Nova log and Nova ad_account_id return 40401
        $this->getAs($this->acmeAdmin, "/api/v1/reconciliation/logs/{$novaLog->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        $this->postAs($this->acmeAdmin, '/api/v1/reconciliation/run', [
            'sync_mode' => 'incremental',
            'ad_account_id' => $this->novaAcc2001->id,
        ])->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('phase5-reconciliation-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function getAs(User $user, string $uri, array $extraHeaders = []): TestResponse
    {
        return $this->getJson($uri, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $extraHeaders
     */
    private function postAs(User $user, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->postJson($uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $extraHeaders
     */
    private function patchAs(User $user, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->patchJson($uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
    }
}
