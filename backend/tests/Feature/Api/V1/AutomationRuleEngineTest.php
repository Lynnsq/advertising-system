<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Automation\RuleEngineService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\RunAutomationRuleJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdEventAnnotation;
use App\Models\AdKeyword;
use App\Models\AdNegativeKeyword;
use App\Models\AdSearchTermMetric;
use App\Models\AuditLog;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AutomationRuleEngineTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $superAdmin;

    private AdAccount $acc1001;

    private AdAccount $acc1003;

    private AdAccount $acc1004;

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
        $this->superAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'superadmin@adops.test')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();
        $this->acc1004 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1004')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach (AdAccount::withoutGlobalScopes()->pluck('id') as $accountId) {
            $limiter->reset((int) $accountId);
        }
    }

    public function test_automation_rule_crud_validation_permissions_and_scope_isolation(): void
    {
        // Operator sees only WM-ACC-1001 rules (3 of 4 Acme rules), never WM-ACC-1003 or Nova
        $opList = $this->getJson('/api/v1/automation/rules?per_page=50', $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $this->assertSame(3, (int) $opList->json('data.pagination.total'));

        $onePRule = AutomationRule::withoutGlobalScopes()->where('seed_key', 'seed-rule-acme-item-1p')->firstOrFail();
        $onePRun = AutomationRuleRun::withoutGlobalScopes()->where('seed_key', 'seed-run-acme-rejected')->firstOrFail();
        $novaRule = AutomationRule::withoutGlobalScopes()->where('seed_key', 'seed-rule-nova-kw-bid')->firstOrFail();
        $novaRun = AutomationRuleRun::withoutGlobalScopes()->where('seed_key', 'seed-run-nova-completed')->firstOrFail();

        // Operator cannot access WM-ACC-1003 rule/run -> 40301
        $this->getJson("/api/v1/automation/rules/{$onePRule->id}", $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/automation/rule-runs/{$onePRun->id}", $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Operator cannot create rule with empty scope_filter or out-of-scope account -> 40301
        $this->postJson('/api/v1/automation/rules', [
            'name' => 'Unscoped Forbidden Rule',
            'entity_type' => 'keyword',
            'conditions' => ['logic' => 'and', 'items' => [['metric' => 'acos', 'operator' => 'gt', 'value' => 30]]],
            'actions' => [['type' => 'adjust_bid_pct', 'value' => -10]],
            'execution_mode' => 'dry_run',
        ], $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->postJson('/api/v1/automation/rules', [
            'name' => 'Out Of Scope 1P Rule',
            'entity_type' => 'keyword',
            'scope_filter' => ['ad_account_ids' => [$this->acc1003->id]],
            'conditions' => ['logic' => 'and', 'items' => [['metric' => 'acos', 'operator' => 'gt', 'value' => 30]]],
            'actions' => [['type' => 'adjust_bid_pct', 'value' => -10]],
            'execution_mode' => 'dry_run',
        ], $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Cross-tenant Nova rule & run return 40401
        $this->getJson("/api/v1/automation/rules/{$novaRule->id}", $this->authHeaders($this->acmeAdmin))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        $this->getJson("/api/v1/automation/rule-runs/{$novaRun->id}", $this->authHeaders($this->acmeAdmin))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Validation errors (invalid cron, incompatible entity/action) -> 422 / 40001
        $this->postJson('/api/v1/automation/rules', [
            'name' => 'Bad Cron Rule',
            'entity_type' => 'keyword',
            'scope_filter' => ['ad_account_ids' => [$this->acc1001->id]],
            'conditions' => ['logic' => 'and', 'items' => [['metric' => 'acos', 'operator' => 'gt', 'value' => 30]]],
            'actions' => [['type' => 'adjust_budget_pct', 'value' => 10]],
            'execution_mode' => 'dry_run',
            'schedule_cron' => 'not-a-cron',
        ], $this->authHeaders($this->acmeOperator))->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Operator CRUD within acc1001
        $createResp = $this->postJson('/api/v1/automation/rules', [
            'name' => 'Operator Scoped Bid Guard',
            'description' => 'Trim high ACOS keywords',
            'entity_type' => 'keyword',
            'scope_filter' => ['ad_account_ids' => [$this->acc1001->id]],
            'conditions' => [
                'logic' => 'and',
                'lookback_days' => 7,
                'attribution_window' => '14d',
                'items' => [['metric' => 'clicks', 'operator' => 'gte', 'value' => 10]],
            ],
            'actions' => [['type' => 'adjust_bid_pct', 'value' => -15, 'min_value' => '0.3000']],
            'execution_mode' => 'dry_run',
            'schedule_cron' => '0 */2 * * *',
            'cooldown_hours' => 12,
        ], $this->authHeaders($this->acmeOperator));
        $createResp->assertStatus(201)->assertJsonPath('data.name', 'Operator Scoped Bid Guard');
        $ruleId = (int) $createResp->json('data.id');

        $this->putJson("/api/v1/automation/rules/{$ruleId}", [
            'name' => 'Operator Scoped Bid Guard v2',
            'is_enabled' => false,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(200)
            ->assertJsonPath('data.name', 'Operator Scoped Bid Guard v2')
            ->assertJsonPath('data.is_enabled', false);

        // Analyst can list US-scoped rules/runs, blocked on mutations -> 40301
        $this->getJson('/api/v1/automation/rules', $this->authHeaders($this->acmeAnalyst))->assertStatus(200);
        $this->getJson('/api/v1/automation/rule-runs', $this->authHeaders($this->acmeAnalyst))->assertStatus(200);
        $this->postJson("/api/v1/automation/rules/{$ruleId}/dry-run", [], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->postJson("/api/v1/automation/rules/{$ruleId}/execute", [], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $pendingSeedRun = AutomationRuleRun::withoutGlobalScopes()->where('seed_key', 'seed-run-acme-pending-approval')->firstOrFail();
        $this->postJson("/api/v1/automation/rule-runs/{$pendingSeedRun->id}/approve", [], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->postJson("/api/v1/automation/rule-runs/{$pendingSeedRun->id}/reject", [], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->deleteJson("/api/v1/automation/rules/{$ruleId}", [], $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $this->getJson("/api/v1/automation/rules/{$ruleId}", $this->authHeaders($this->acmeOperator))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Superadmin without X-Tenant-Id -> 40001
        $this->getJson('/api/v1/automation/rules', $this->authHeaders($this->superAdmin))
            ->assertStatus(400)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);
    }

    public function test_dry_run_evaluates_bcmath_metrics_and_floors_without_mutating_entities(): void
    {
        $kw06 = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-06')->firstOrFail();
        $this->assertSame('0.7800', (string) $kw06->bid);

        $ruleResp = $this->postJson('/api/v1/automation/rules', [
            'name' => 'Dry Run Bid Clamp Preview',
            'entity_type' => 'keyword',
            'scope_filter' => ['ad_account_ids' => [$this->acc1001->id]],
            'conditions' => [
                'logic' => 'and',
                'lookback_days' => 14,
                'attribution_window' => '14d',
                'items' => [
                    ['metric' => 'clicks', 'operator' => 'gte', 'value' => 1],
                    ['metric' => 'spend', 'operator' => 'gt', 'value' => 0],
                ],
            ],
            'actions' => [['type' => 'adjust_bid_pct', 'value' => -80]],
            'execution_mode' => 'dry_run',
            'cooldown_hours' => 24,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(201);

        $ruleId = (int) $ruleResp->json('data.id');
        $auditBefore = AuditLog::withoutGlobalScope(AuditLogScope::class)->where('action', 'automation_rule_execute')->count();

        $dryResp = $this->postJson("/api/v1/automation/rules/{$ruleId}/dry-run", [], $this->authHeaders($this->acmeOperator));
        $dryResp->assertStatus(200)
            ->assertJsonPath('data.run_mode', 'dry_run')
            ->assertJsonPath('data.status', 'previewed')
            ->assertJsonPath('data.matched_count', 10)
            ->assertJsonPath('data.executed_count', 0);

        $kw06Preview = collect((array) $dryResp->json('data.preview_items'))->firstWhere('entity_id', $kw06->id);
        $this->assertNotNull($kw06Preview);
        $this->assertSame('0.7800', $kw06Preview['before_value']);
        // 0.7800 * 0.20 = 0.1560 -> clamped upward to SP Manual min bid $0.3000
        $this->assertSame('0.3000', $kw06Preview['after_value']);
        $this->assertArrayHasKey('spend', (array) $kw06Preview['metrics']);

        // DB & audit untouched
        $this->assertSame('0.7800', (string) $kw06->fresh()?->bid);
        $this->assertSame($auditBefore, AuditLog::withoutGlobalScope(AuditLogScope::class)->where('action', 'automation_rule_execute')->count());
    }

    public function test_approval_mode_approve_reject_and_40901_conflicts(): void
    {
        $caCamp = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1008')->firstOrFail();
        $origCaBudget = (string) $caCamp->daily_budget;

        $ruleResp = $this->postJson('/api/v1/automation/rules', [
            'name' => 'CAD Campaign Budget Boost (Approval)',
            'entity_type' => 'campaign',
            'scope_filter' => ['ad_account_ids' => [$this->acc1004->id]],
            'conditions' => [
                'logic' => 'or',
                'lookback_days' => 14,
                'attribution_window' => '30d',
                'items' => [['metric' => 'roas', 'operator' => '>=', 'value' => 1.5]],
            ],
            'actions' => [['type' => 'adjust_budget_pct', 'value' => 20]],
            'execution_mode' => 'approval',
            'cooldown_hours' => 0,
        ], $this->authHeaders($this->acmeAdmin))->assertStatus(201);

        $ruleId = (int) $ruleResp->json('data.id');

        // 1. Trigger -> pending_approval without mutating campaign
        $pendingResp = $this->postJson("/api/v1/automation/rules/{$ruleId}/execute", [], $this->authHeaders($this->acmeAdmin));
        $pendingResp->assertStatus(200)
            ->assertJsonPath('data.run_mode', 'approval')
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.matched_count', 2)
            ->assertJsonPath('data.executed_count', 0);

        $runId1 = (int) $pendingResp->json('data.id');
        $this->assertSame($origCaBudget, (string) $caCamp->fresh()?->daily_budget);

        // 2. Reject run -> rejected, campaign untouched, second decision returns 40901
        $rejectResp = $this->postJson("/api/v1/automation/rule-runs/{$runId1}/reject", [
            'decision_note' => 'Holding CAD budget for review',
        ], $this->authHeaders($this->acmeAdmin));
        $rejectResp->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_note', 'Holding CAD budget for review')
            ->assertJsonPath('data.decided_by_user_id', $this->acmeAdmin->id);
        $this->assertSame($origCaBudget, (string) $caCamp->fresh()?->daily_budget);

        $this->postJson("/api/v1/automation/rule-runs/{$runId1}/approve", [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // 3. Re-trigger & Approve -> executes with BCMath, logs AuditLog & AdEventAnnotation, second approve returns 40901
        $pendingResp2 = $this->postJson("/api/v1/automation/rules/{$ruleId}/execute", [], $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $runId2 = (int) $pendingResp2->json('data.id');

        $approveResp = $this->postJson("/api/v1/automation/rule-runs/{$runId2}/approve", [
            'decision_note' => 'Approved Q4 scale',
        ], $this->authHeaders($this->acmeAdmin));
        $approveResp->assertStatus(200)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.executed_count', 2)
            ->assertJsonPath('data.decision_note', 'Approved Q4 scale');

        $expectedBudget = bcmul($origCaBudget, '1.20', 2);
        $this->assertSame($expectedBudget, (string) $caCamp->fresh()?->daily_budget);

        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'automation')
                ->where('action', 'automation_rule_run_approve')
                ->where('auditable_id', $runId2)
                ->exists(),
        );
        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'automation')
                ->where('action', 'automation_rule_execute')
                ->where('actor_type', 'rule')
                ->exists(),
        );
        $this->assertTrue(
            AdEventAnnotation::withoutGlobalScopes()
                ->where('account_id', $this->acc1004->id)
                ->where('event_type', 'rule_executed')
                ->exists(),
        );

        $this->postJson("/api/v1/automation/rule-runs/{$runId2}/reject", [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);
    }

    public function test_auto_mode_dispatches_automation_queue_executes_and_enforces_cooldown(): void
    {
        $kw06 = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-06')->firstOrFail();

        $ruleResp = $this->postJson('/api/v1/automation/rules', [
            'name' => 'Auto Keyword Floor Guard',
            'entity_type' => 'keyword',
            'scope_filter' => ['ad_account_ids' => [$this->acc1001->id]],
            'conditions' => [
                'logic' => 'and',
                'lookback_days' => 7,
                'attribution_window' => '14d',
                'items' => [['metric' => 'clicks', 'operator' => 'gte', 'value' => 1]],
            ],
            'actions' => [['type' => 'adjust_bid_pct', 'value' => -80]],
            'execution_mode' => 'auto',
            'cooldown_hours' => 24,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(201);

        $ruleId = (int) $ruleResp->json('data.id');

        // 1. Queue::fake() verifies dispatch onto 'automation' queue
        $originalQueue = Queue::getFacadeRoot();
        Queue::fake();

        $queuedResp = $this->postJson("/api/v1/automation/rules/{$ruleId}/execute", [], $this->authHeaders($this->acmeOperator));
        $queuedResp->assertStatus(200)
            ->assertJsonPath('data.run_mode', 'auto')
            ->assertJsonPath('data.status', 'queued');

        $runId = (int) $queuedResp->json('data.id');
        Queue::assertPushedOn('automation', RunAutomationRuleJob::class, static fn (RunAutomationRuleJob $job): bool => $job->runId === $runId);
        Queue::swap($originalQueue);

        // 2. Run job synchronously (mirrors queue worker)
        (new RunAutomationRuleJob($runId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(RuleEngineService::class),
        );

        $completedRun = AutomationRuleRun::withoutGlobalScopes()->findOrFail($runId);
        $this->assertSame('completed', $completedRun->status);
        $this->assertSame(10, (int) $completedRun->executed_count);
        $this->assertSame('0.3000', (string) $kw06->fresh()?->bid);
        $this->assertNotNull(AutomationRule::withoutGlobalScopes()->findOrFail($ruleId)->last_run_at);

        // 3. Running dry-run again within 24h cooldown skips all 10 already-executed keywords
        $cooldownResp = $this->postJson("/api/v1/automation/rules/{$ruleId}/dry-run", [], $this->authHeaders($this->acmeOperator));
        $cooldownResp->assertStatus(200)
            ->assertJsonPath('data.matched_count', 10)
            ->assertJsonPath('data.skipped_count', 10)
            ->assertJsonPath('data.preview_items.0.status', 'skipped')
            ->assertJsonPath('data.preview_items.0.cooldown_skipped', true)
            ->assertJsonPath('data.preview_items.0.reason', 'cooldown_active');
    }

    public function test_search_term_negative_keyword_rule_and_artisan_run_rules_command(): void
    {
        $ruleResp = $this->postJson('/api/v1/automation/rules', [
            'name' => 'Auto Search Term Waste Negation',
            'entity_type' => 'search_term',
            'scope_filter' => ['ad_account_ids' => [$this->acc1001->id]],
            'conditions' => [
                'logic' => 'and',
                'lookback_days' => 14,
                'attribution_window' => '14d',
                'items' => [
                    ['metric' => 'clicks', 'operator' => 'gte', 'value' => 10],
                    ['metric' => 'orders', 'operator' => 'eq', 'value' => 0],
                ],
            ],
            'actions' => [['type' => 'add_negative_keyword', 'match_type' => 'negative_exact', 'level' => 'campaign']],
            'execution_mode' => 'auto',
            'cooldown_hours' => 24,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(201);

        $ruleId = (int) $ruleResp->json('data.id');

        $execResp = $this->postJson("/api/v1/automation/rules/{$ruleId}/execute", [], $this->authHeaders($this->acmeOperator));
        $execResp->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');
        $this->assertGreaterThanOrEqual(1, (int) $execResp->json('data.executed_count'));

        $this->assertTrue(
            AdNegativeKeyword::withoutGlobalScopes()
                ->where('ad_account_id', $this->acc1001->id)
                ->where('keyword_text', 'cheap hotel pillow bulk')
                ->where('match_type', 'negative_exact')
                ->exists(),
        );
        $this->assertTrue(
            AdSearchTermMetric::withoutGlobalScopes()
                ->where('account_id', $this->acc1001->id)
                ->where('search_term', 'cheap hotel pillow bulk')
                ->where('harvested_status', 'negated')
                ->exists(),
        );

        // Verify Artisan automation:run-rules command on a due rule
        $dueRule = AutomationRule::withoutGlobalScopes()->where('seed_key', 'seed-rule-acme-cmp-roas')->firstOrFail();
        $dueRule->forceFill(['last_run_at' => null])->save();
        $runsBefore = AutomationRuleRun::withoutGlobalScopes()->where('rule_id', $dueRule->id)->count();

        $exit = Artisan::call('automation:run-rules', [
            '--tenant' => 'acme_global',
            '--rule' => (string) $dueRule->id,
        ]);
        $this->assertSame(0, $exit);
        $this->assertSame($runsBefore + 1, AutomationRuleRun::withoutGlobalScopes()->where('rule_id', $dueRule->id)->count());
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('automation-rule-engine-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }
}
