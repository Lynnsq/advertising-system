<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Export\AdExportDatasetBuilder;
use App\Domain\Export\AdExportWriterFactory;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\GenerateAdExportJob;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdDailyMetric;
use App\Models\AdEventAnnotation;
use App\Models\AdGroup;
use App\Models\AdItem;
use App\Models\AdKeyword;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\AutomationRuleRun;
use App\Models\CatalogProduct;
use App\Models\Department;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ApprovalWorkflowAndFineDataScopeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private Tenant $nova;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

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
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();
        $this->acc1003 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1003')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach (AdAccount::withoutGlobalScopes()->pluck('id') as $accountId) {
            $limiter->reset((int) $accountId);
        }
    }

    public function test_tenant_approval_policy_settings_and_sensitive_operation_interception_flow(): void
    {
        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $cmp1003 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();

        // 1. GET/PUT /api/v1/settings/tenant for approval policy configuration
        $getSettings = $this->getAs($this->acmeAdmin, '/api/v1/settings/tenant')->assertStatus(200);
        $getSettings
            ->assertJsonPath('data.settings.approval_enabled', true)
            ->assertJsonPath('data.settings.approval_budget_threshold', 1000)
            ->assertJsonPath('data.settings.approval_budget_increase_amount', 200)
            ->assertJsonPath('data.settings.approval_budget_increase_pct', 50)
            ->assertJsonPath('data.settings.approval_batch_pause_threshold', 2);

        // Operator lacks settings.tenant.manage -> 40301
        $this->putAs($this->acmeOperator, '/api/v1/settings/tenant', [
            'settings' => ['approval_enabled' => false],
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Admin updates thresholds while preserving masked secrets
        $putSettings = $this->putAs($this->acmeAdmin, '/api/v1/settings/tenant', [
            'settings' => [
                'approval_enabled' => true,
                'approval_budget_threshold' => 950,
                'approval_budget_increase_amount' => 200,
                'approval_budget_increase_pct' => 50,
                'approval_batch_pause_threshold' => 2,
                'dingtalk_webhook_url' => '****',
            ],
        ])->assertStatus(200);

        $putSettings
            ->assertJsonPath('data.settings.approval_enabled', true)
            ->assertJsonPath('data.settings.approval_budget_threshold', 950)
            ->assertJsonPath('data.settings.approval_budget_increase_amount', 200)
            ->assertJsonPath('data.settings.approval_budget_increase_pct', 50)
            ->assertJsonPath('data.settings.approval_batch_pause_threshold', 2);

        $freshAcme = $this->acme->fresh();
        $this->assertSame(
            'https://oapi.dingtalk.com/robot/send?access_token=acme_mock_token_1234567890',
            $freshAcme?->settings['dingtalk_webhook_url'] ?? null,
        );

        // 2. Small budget increase & decrease do NOT intercept (200); invalid budget still returns 422
        $this->patchAs($this->acmeOperator, "/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '150.00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200)->assertJsonPath('data.daily_budget', '150.00');

        $this->patchAs($this->acmeOperator, "/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '120.00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200)->assertJsonPath('data.daily_budget', '120.00');

        $this->patchAs($this->acmeOperator, "/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '5.00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // 3. Operator exceeds % increase threshold via PATCH /ads/campaigns/{id}/inline -> 202 pending_approval
        $inlineIntercept = $this->patchAs($this->acmeOperator, "/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '190.00',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $inlineIntercept->assertStatus(202)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.approval_required', true)
            ->assertJsonPath('data.execution_status', 'pending_approval')
            ->assertJsonPath('data.approval_request.trigger_type', 'sensitive_op')
            ->assertJsonPath('data.approval_request.status', 'pending')
            ->assertJsonPath('data.approval_request.requester_id', (int) $this->acmeOperator->id)
            ->assertJsonPath('data.approval_request.payload.entity_type', 'campaign')
            ->assertJsonPath('data.approval_request.payload.entity_id', (int) $cmp1001->id)
            ->assertJsonPath('data.approval_request.payload.changes.daily_budget', '190.00');

        $inlineApprovalId = (int) $inlineIntercept->json('data.approval_request.id');
        $this->assertGreaterThan(0, $inlineApprovalId);

        // Target campaign remains untouched in DB!
        $this->assertSame('120.00', (string) $cmp1001->fresh()?->daily_budget);

        // AuditLog recorded with execution_status='pending_approval'
        $pendingAudit = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('module', 'approvals')
            ->where('auditable_type', AdCampaign::class)
            ->where('auditable_id', $cmp1001->id)
            ->where('execution_status', 'pending_approval')
            ->latest('id')
            ->first();
        $this->assertNotNull($pendingAudit);
        $this->assertSame($inlineApprovalId, (int) ($pendingAudit->after_snapshot['approval_request_id'] ?? 0));

        // 4. Operator exceeds absolute threshold & increase amount via PUT /ads/campaigns/{id} -> 202 pending_approval
        $putIntercept = $this->putAs($this->acmeOperator, "/api/v1/ads/campaigns/{$cmp1002->id}", [
            'name' => $cmp1002->name,
            'daily_budget' => '1000.00',
        ]);

        $putIntercept->assertStatus(202)
            ->assertJsonPath('data.approval_required', true)
            ->assertJsonPath('data.execution_status', 'pending_approval')
            ->assertJsonPath('data.approval_request.trigger_type', 'sensitive_op')
            ->assertJsonPath('data.approval_request.status', 'pending');

        $putApprovalId = (int) $putIntercept->json('data.approval_request.id');
        $this->assertSame('180.00', (string) $cmp1002->fresh()?->daily_budget);

        // 5. Batch pause: 1 campaign (< 2) passes directly; >= 2 campaigns intercepted (202) and remain enabled
        $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1003->id],
            'action' => 'pause',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200)->assertJsonPath('data.succeeded', 1);
        $this->assertSame('paused', $cmp1003->fresh()?->status);

        // Re-enable CMP-ACME-1003 for clean state
        $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1003->id],
            'action' => 'enable',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200);

        $batchPauseIntercept = $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1001->id, $cmp1002->id],
            'action' => 'pause',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $batchPauseIntercept->assertStatus(202)
            ->assertJsonPath('data.approval_required', true)
            ->assertJsonPath('data.execution_status', 'pending_approval')
            ->assertJsonPath('data.approval_request.action_type', 'batch_pause_campaigns')
            ->assertJsonPath('data.approval_request.status', 'pending');

        $batchPauseApprovalId = (int) $batchPauseIntercept->json('data.approval_request.id');
        $this->assertSame('enabled', $cmp1001->fresh()?->status);
        $this->assertSame('enabled', $cmp1002->fresh()?->status);

        // Batch budget increase also intercepted
        $this->postAs($this->acmeOperator, '/api/v1/ads/campaigns/batch', [
            'ids' => [$cmp1001->id, $cmp1002->id],
            'action' => 'adjust_daily_budget_pct',
            'value_type' => 'percent',
            'value' => 60,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(202)->assertJsonPath('data.execution_status', 'pending_approval');

        $this->assertSame('120.00', (string) $cmp1001->fresh()?->daily_budget);
        $this->assertSame('180.00', (string) $cmp1002->fresh()?->daily_budget);

        // 6. Operator cannot approve or reject -> 40301
        $this->postAs($this->acmeOperator, "/api/v1/approvals/{$inlineApprovalId}/approve", [
            'decision_note' => 'Self approve attempt',
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->postAs($this->acmeOperator, "/api/v1/approvals/{$inlineApprovalId}/reject", [
            'decision_note' => 'Self reject attempt',
        ])->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // 7. Self-approval prevention for a user WITH approvals.manage whose requester_id === approver_id -> 40301
        $novaPending = ApprovalRequest::withoutGlobalScopes()
            ->where('tenant_id', $this->nova->id)
            ->where('seed_key', 'seed-approval-nova-pending')
            ->firstOrFail();

        $this->postAs($this->novaAdmin, "/api/v1/approvals/{$novaPending->id}/approve")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->postAs($this->novaAdmin, "/api/v1/approvals/{$novaPending->id}/reject")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Also test inside Acme: admin cannot approve a request they created
        $adminSelfApproval = ApprovalRequest::withoutGlobalScopes()->create([
            'tenant_id' => $this->acme->id,
            'requester_id' => $this->acmeAdmin->id,
            'trigger_type' => 'sensitive_op',
            'action_type' => 'campaign_budget_increase',
            'target_summary' => 'Self approval guard check',
            'payload' => [
                'entity_type' => 'campaign',
                'entity_id' => (int) $cmp1001->id,
                'changes' => ['daily_budget' => '195.00'],
            ],
            'risk_reason' => 'Self-approval test',
            'status' => 'pending',
        ]);

        $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$adminSelfApproval->id}/approve")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Operator cannot view another requester's request -> 40301
        $this->getAs($this->acmeOperator, "/api/v1/approvals/{$adminSelfApproval->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // 8. Supervisor (admin@acme.test) approves single inline request -> executes & updates DB + audit + annotation
        $approveInline = $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$inlineApprovalId}/approve", [
            'decision_note' => 'Approved for Q4 bedding scale-up',
        ]);

        $approveInline->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('data.approver_id', (int) $this->acmeAdmin->id)
            ->assertJsonPath('data.decision_note', 'Approved for Q4 bedding scale-up');

        $this->assertNotNull($approveInline->json('data.decided_at'));
        $this->assertNotNull($approveInline->json('data.executed_at'));

        $cmp1001Fresh = $cmp1001->fresh();
        $this->assertSame('190.00', (string) $cmp1001Fresh?->daily_budget);
        $this->assertSame('synced', $cmp1001Fresh?->sync_state);

        $this->assertTrue(AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('module', 'approvals')
            ->where('action', 'approve_request')
            ->where('auditable_type', ApprovalRequest::class)
            ->where('auditable_id', $inlineApprovalId)
            ->where('execution_status', 'success')
            ->exists());

        $this->assertTrue(AdEventAnnotation::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('account_id', $this->acc1001->id)
            ->where('entity_type', 'campaign')
            ->where('entity_id', $cmp1001->id)
            ->where('event_type', 'budget_change')
            ->where('event_date', Carbon::now($this->acc1001->timezone ?: 'UTC')->format('Y-m-d'))
            ->exists());

        // Second approve or reject on already executed request returns 409 (40901)
        $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$inlineApprovalId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);
        $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$inlineApprovalId}/reject")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // 9. Supervisor approves batch pause request -> both campaigns become paused in DB
        $approveBatch = $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$batchPauseApprovalId}/approve", [
            'decision_note' => 'Pause both campaigns after Cyber Week',
        ]);
        $approveBatch->assertStatus(200)
            ->assertJsonPath('data.status', 'executed');
        $this->assertSame('paused', $cmp1001->fresh()?->status);
        $this->assertSame('paused', $cmp1002->fresh()?->status);

        // 10. Supervisor rejects PUT budget increase with decision_note -> target unchanged
        $rejectPut = $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$putApprovalId}/reject", [
            'decision_note' => 'Exceeds quarterly channel cap',
        ]);

        $rejectPut->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_note', 'Exceeds quarterly channel cap')
            ->assertJsonPath('data.executed_at', null);
        $this->assertNotNull($rejectPut->json('data.decided_at'));
        $this->assertSame('180.00', (string) $cmp1002->fresh()?->daily_budget);

        // Second reject -> 40901
        $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$putApprovalId}/reject")
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // 11. Cross-tenant approval access returns 40401
        foreach ([
            ['GET', "/api/v1/approvals/{$novaPending->id}"],
            ['POST', "/api/v1/approvals/{$novaPending->id}/approve"],
            ['POST', "/api/v1/approvals/{$novaPending->id}/reject"],
        ] as [$method, $uri]) {
            $this->jsonAs($this->acmeAdmin, $method, $uri)
                ->assertStatus(404)
                ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        }

        // 12. List & filter /api/v1/approvals (tab, trigger_type, keyword, summary)
        $listResp = $this->getAs(
            $this->acmeAdmin,
            '/api/v1/approvals?tab=history&trigger_type=sensitive_op&keyword=Batch%20pause',
        )->assertStatus(200);
        $this->assertNotEmpty($listResp->json('data.items'));
        $this->assertGreaterThanOrEqual(2, (int) $listResp->json('data.summary.executed'));
        $this->assertGreaterThanOrEqual(2, (int) $listResp->json('data.summary.rejected'));

        // 13. Disabling approval_enabled allows high-budget mutation directly without interception
        $this->putAs($this->acmeAdmin, '/api/v1/settings/tenant', [
            'settings' => ['approval_enabled' => false],
        ])->assertStatus(200);

        $this->patchAs($this->acmeOperator, "/api/v1/ads/campaigns/{$cmp1001->id}/inline", [
            'field' => 'daily_budget',
            'value' => '1500.00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(200)->assertJsonPath('data.daily_budget', '1500.00');
    }

    public function test_automation_rule_approval_mode_bridges_to_approval_center_approve_and_reject(): void
    {
        $kw01 = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-01')->firstOrFail();
        $origBid = (string) $kw01->bid;
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();

        // 1. Operator creates an approval-mode rule targeting WM-ACC-1001 keywords
        $ruleCreate = $this->postAs($this->acmeOperator, '/api/v1/automation/rules', [
            'name' => 'Phase 5 Bridged Approval Bid Trim',
            'entity_type' => 'keyword',
            'scope_filter' => [
                'ad_account_ids' => [$this->acc1001->id],
                'campaign_ids' => [$cmp1002->id],
            ],
            'conditions' => [
                'logic' => 'and',
                'lookback_days' => 14,
                'attribution_window' => '14d',
                'items' => [['metric' => 'clicks', 'operator' => 'gte', 'value' => 1]],
            ],
            'actions' => [['type' => 'adjust_bid_pct', 'value' => -10]],
            'execution_mode' => 'approval',
            'cooldown_hours' => 0,
        ])->assertStatus(201);

        $ruleId = (int) $ruleCreate->json('data.id');

        // 2. Trigger execution -> creates AutomationRuleRun(pending_approval) AND ApprovalRequest(trigger_type='rule_action')
        $execResp = $this->postAs($this->acmeOperator, "/api/v1/automation/rules/{$ruleId}/execute")->assertStatus(200);
        $runId = (int) $execResp->json('data.id');
        $this->assertSame('pending_approval', $execResp->json('data.status'));
        $this->assertGreaterThan(0, (int) $execResp->json('data.matched_count'));

        /** @var ApprovalRequest $approval */
        $approval = ApprovalRequest::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('trigger_type', 'rule_action')
            ->where('payload->rule_run_id', $runId)
            ->firstOrFail();

        $this->assertSame('pending', $approval->status);
        $this->assertSame('automation_rule_run', $approval->action_type);
        $this->assertSame((int) $this->acmeOperator->id, (int) $approval->requester_id);

        // 3. Supervisor approves via /api/v1/approvals/{id}/approve -> executes rule run & updates both tables
        $approveResp = $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$approval->id}/approve", [
            'decision_note' => 'Approved via Approval Center',
        ])->assertStatus(200);

        $approveResp
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('data.decision_note', 'Approved via Approval Center')
            ->assertJsonPath('data.payload.execution_result.rule_run_id', $runId)
            ->assertJsonPath('data.payload.execution_result.run_status', 'completed');

        $freshRun = AutomationRuleRun::withoutGlobalScopes()->findOrFail($runId);
        $this->assertSame('completed', $freshRun->status);
        $this->assertGreaterThan(0, (int) $freshRun->executed_count);
        $this->assertSame((int) $this->acmeAdmin->id, (int) $freshRun->decided_by_user_id);

        // Keyword bid in DB actually updated (10% reduction)
        $expectedBid = bcmul($origBid, '0.90', 4);
        $this->assertSame($expectedBid, (string) $kw01->fresh()?->bid);

        // 4. Second run triggered by operator -> rejected via /api/v1/approvals/{id}/reject -> updates both tables
        $execResp2 = $this->postAs($this->acmeOperator, "/api/v1/automation/rules/{$ruleId}/execute")->assertStatus(200);
        $runId2 = (int) $execResp2->json('data.id');

        /** @var ApprovalRequest $approval2 */
        $approval2 = ApprovalRequest::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('trigger_type', 'rule_action')
            ->where('payload->rule_run_id', $runId2)
            ->firstOrFail();

        $rejectResp = $this->postAs($this->acmeAdmin, "/api/v1/approvals/{$approval2->id}/reject", [
            'decision_note' => 'Hold keyword bid cuts during promo',
        ])->assertStatus(200);

        $rejectResp
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_note', 'Hold keyword bid cuts during promo');

        $freshRun2 = AutomationRuleRun::withoutGlobalScopes()->findOrFail($runId2);
        $this->assertSame('rejected', $freshRun2->status);
        $this->assertSame(0, (int) $freshRun2->executed_count);
        $this->assertSame('Hold keyword bid cuts during promo', $freshRun2->decision_note);
        $this->assertSame($expectedBid, (string) $kw01->fresh()?->bid);

        // 5. Seeded rule run approved via /automation/rule-runs/{id}/approve also syncs linked ApprovalRequest
        $seededRuleRun = AutomationRuleRun::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-run-acme-pending-approval')
            ->firstOrFail();
        $seededRuleApproval = ApprovalRequest::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-approval-acme-pending-rule')
            ->firstOrFail();

        $this->postAs($this->acmeAdmin, "/api/v1/automation/rule-runs/{$seededRuleRun->id}/approve", [
            'note' => 'Approved from rule run endpoint',
        ])->assertStatus(200);

        $this->assertSame('executed', $seededRuleApproval->fresh()?->status);
    }

    public function test_fine_grained_sku_and_campaign_data_scopes_across_entities_analytics_and_export(): void
    {
        Storage::fake('local');
        Queue::fake();

        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $cmp1002 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $cmp1003 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();
        $cmp1004 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1004')->firstOrFail();
        $cmp1006 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1006')->firstOrFail();
        $cmpDss02 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-DSS-02')->firstOrFail();
        $novaCampaign = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-NOVA-2001')->firstOrFail();

        // 1. IAM data-scopes options & seeded US 1P Brand Team fine-grained scope
        $scopesIndex = $this->getAs($this->acmeAdmin, '/api/v1/iam/data-scopes')->assertStatus(200);
        $this->assertNotEmpty($scopesIndex->json('data.options.campaigns'));
        $this->assertNotEmpty($scopesIndex->json('data.options.skus'));
        $us1pDept = Department::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('name', 'US 1P Brand Team')
            ->firstOrFail();
        $us1pScopeItem = collect((array) $scopesIndex->json('data.items'))
            ->first(static fn (array $item): bool => ($item['subject_type'] ?? null) === 'department' && (int) ($item['subject_id'] ?? 0) === (int) $us1pDept->id);
        $this->assertNotNull($us1pScopeItem);
        $this->assertEqualsCanonicalizing(['ACME-PRO-001', 'ACME-PRO-002'], $us1pScopeItem['sku_list'] ?? []);
        $this->assertEqualsCanonicalizing([(int) $cmp1006->id, (int) $cmpDss02->id], $us1pScopeItem['campaign_ids'] ?? []);

        // Cross-tenant campaign_ids rejected with 422 in PUT /iam/data-scopes
        $this->putAs($this->acmeAdmin, '/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $this->acmeOperator->id,
            'scope_mode' => 'custom',
            'campaign_ids' => [$novaCampaign->id],
        ])->assertStatus(422)->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // 2. SKU-only scope user (sku_list: ['ACME-HM-001'])
        $skuUser = $this->createAcmeOperatorUser('sku-scope@acme.test', 'SKU Scoped Operator');
        $this->putAs($this->acmeAdmin, '/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $skuUser->id,
            'scope_mode' => 'custom',
            'platform_ids' => [],
            'store_ids' => [],
            'ad_account_ids' => [],
            'sku_list' => ['ACME-HM-001'],
            'campaign_ids' => [],
        ])->assertStatus(200);

        // Catalog, AdItem, Campaign, AdGroup, Keyword, NegativeKeyword visibility
        $skuCatalog = $this->getAs($skuUser, '/api/v1/catalog/products?per_page=50')->assertStatus(200);
        $this->assertSame(1, (int) $skuCatalog->json('data.pagination.total'));
        $this->assertSame('ACME-HM-001', $skuCatalog->json('data.items.0.sku'));

        $skuItems = $this->getAs($skuUser, '/api/v1/ads/items?per_page=50')->assertStatus(200);
        $this->assertSame(3, (int) $skuItems->json('data.pagination.total'));
        $this->assertEqualsCanonicalizing(
            ['ITEM-ACME-01', 'ITEM-ACME-05', 'ITEM-ACME-08'],
            collect((array) $skuItems->json('data.items'))->pluck('external_id')->all(),
        );

        $skuCampaigns = $this->getAs($skuUser, '/api/v1/ads/campaigns?per_page=50')->assertStatus(200);
        $this->assertSame(3, (int) $skuCampaigns->json('data.pagination.total'));
        $this->assertEqualsCanonicalizing(
            ['CMP-ACME-1001', 'CMP-ACME-1002', 'CMP-ACME-1003'],
            collect((array) $skuCampaigns->json('data.items'))->pluck('external_id')->all(),
        );

        $skuGroups = $this->getAs($skuUser, '/api/v1/ads/ad-groups?per_page=50')->assertStatus(200);
        $this->assertSame(3, (int) $skuGroups->json('data.pagination.total'));
        $this->assertEqualsCanonicalizing(
            ['AG-ACME-1001A', 'AG-ACME-1002A', 'AG-ACME-1003A'],
            collect((array) $skuGroups->json('data.items'))->pluck('external_id')->all(),
        );

        $skuKeywords = $this->getAs($skuUser, '/api/v1/ads/keywords?per_page=50')->assertStatus(200);
        $this->assertSame(6, (int) $skuKeywords->json('data.pagination.total'));
        $this->assertEqualsCanonicalizing(
            ['KW-ACME-01', 'KW-ACME-02', 'KW-ACME-03', 'KW-ACME-07', 'KW-ACME-08', 'KW-ACME-09'],
            collect((array) $skuKeywords->json('data.items'))->pluck('external_id')->all(),
        );

        $skuNegs = $this->getAs($skuUser, '/api/v1/ads/negative-keywords?per_page=50')->assertStatus(200);
        $this->assertSame(4, (int) $skuNegs->json('data.pagination.total'));

        // Out-of-scope SKU / AdGroup / Keyword / Campaign mutations -> 40301
        $outProd = CatalogProduct::withoutGlobalScopes()->where('sku', 'ACME-HM-002')->firstOrFail();
        $outItem = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-02')->firstOrFail();
        $outGroup = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1001B')->firstOrFail();
        $outKw = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-04')->firstOrFail();

        $this->patchAs($skuUser, "/api/v1/catalog/products/{$outProd->id}/guard", ['auto_pause_on_stockout' => false])
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->patchAs($skuUser, "/api/v1/ads/items/{$outItem->id}/inline", ['field' => 'status', 'value' => 'paused'])
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->patchAs($skuUser, "/api/v1/ads/ad-groups/{$outGroup->id}/inline", ['field' => 'status', 'value' => 'paused'])
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->patchAs($skuUser, "/api/v1/ads/keywords/{$outKw->id}/inline", ['field' => 'status', 'value' => 'paused'])
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->patchAs($skuUser, "/api/v1/ads/campaigns/{$cmp1004->id}/inline", ['field' => 'status', 'value' => 'paused'])
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Dashboard KPI / Trends / Drilldown reflect ONLY ACME-HM-001 item metrics!
        $scopedItemIds = AdItem::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('sku', 'ACME-HM-001')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $expectedItemRow = AdDailyMetric::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('entity_type', 'item')
            ->whereIn('entity_id', $scopedItemIds)
            ->whereBetween('metric_date', ['2026-11-07', '2026-12-06'])
            ->selectRaw('SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(spend) as spend, SUM(sales_14d) as sales, SUM(orders_14d) as orders')
            ->first();
        $this->assertNotNull($expectedItemRow);

        $skuKpi = $this->getAs($skuUser, '/api/v1/dashboard/kpi?date_from=2026-11-07&date_to=2026-12-06')->assertStatus(200);
        $this->assertSame((int) $expectedItemRow->impressions, (int) $skuKpi->json('data.current.impressions'));
        $this->assertSame((int) $expectedItemRow->clicks, (int) $skuKpi->json('data.current.clicks'));
        $this->assertSame((int) $expectedItemRow->orders, (int) $skuKpi->json('data.current.orders'));
        $this->assertSame(0, bccomp((string) $skuKpi->json('data.current.spend'), (string) $expectedItemRow->spend, 2));
        $this->assertSame(0, bccomp((string) $skuKpi->json('data.current.sales'), (string) $expectedItemRow->sales, 2));

        // Strictly less than full WM-ACC-1001 spend
        $acc1001Kpi = $this->getAs($this->acmeAdmin, "/api/v1/dashboard/kpi?date_from=2026-11-07&date_to=2026-12-06&ad_account_id={$this->acc1001->id}")
            ->assertStatus(200);
        $this->assertSame(-1, bccomp((string) $skuKpi->json('data.current.spend'), (string) $acc1001Kpi->json('data.current.spend'), 2));

        // Trends totals & annotations respect SKU scope
        $skuTrends = $this->getAs($skuUser, '/api/v1/dashboard/trends?date_from=2026-11-07&date_to=2026-12-06&granularity=day')
            ->assertStatus(200);
        $this->assertSame($skuKpi->json('data.current.spend'), $skuTrends->json('data.totals.spend'));

        // Drilldown campaign & ad_group respect SKU scope
        $skuCmpDrill = $this->getAs($skuUser, '/api/v1/analytics/drilldown?level=campaign&date_from=2026-11-07&date_to=2026-12-06')
            ->assertStatus(200);
        $this->assertSame(3, (int) $skuCmpDrill->json('data.pagination.total'));
        $this->assertSame($skuKpi->json('data.current.spend'), $skuCmpDrill->json('data.summary.spend'));

        $skuGroupDrill = $this->getAs($skuUser, '/api/v1/analytics/drilldown?level=ad_group&date_from=2026-11-07&date_to=2026-12-06')
            ->assertStatus(200);
        $this->assertSame(3, (int) $skuGroupDrill->json('data.pagination.total'));
        $this->assertEqualsCanonicalizing(
            ['AG-ACME-1001A', 'AG-ACME-1002A', 'AG-ACME-1003A'],
            collect((array) $skuGroupDrill->json('data.items'))->pluck('code')->all(),
        );

        // OpenSpout CSV export for SKU-scoped user exports ONLY ACME-HM-001 rows
        $exportResp = $this->postAs($skuUser, '/api/v1/exports', [
            'dataset' => 'items',
            'format' => 'csv',
        ])->assertStatus(202);
        $taskId = (int) $exportResp->json('data.id');
        (new GenerateAdExportJob($taskId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(AdExportDatasetBuilder::class),
            app(AdExportWriterFactory::class),
        );
        $csvRaw = $this->getAs($skuUser, "/api/v1/tasks/{$taskId}/download")->assertStatus(200)->streamedContent();
        $csvRows = $this->parseCsvWithBom($csvRaw);
        $this->assertCount(4, $csvRows); // header + 3 ACME-HM-001 items
        $skuIdx = array_search('SKU', $csvRows[0], true);
        $this->assertIsInt($skuIdx);
        foreach (array_slice($csvRows, 1) as $row) {
            $this->assertSame('ACME-HM-001', $row[$skuIdx]);
        }

        // 3. Campaign-only scope user (campaign_ids: [CMP-ACME-1002])
        $cmpUser = $this->createAcmeOperatorUser('cmp-scope@acme.test', 'Campaign Scoped Operator');
        $this->putAs($this->acmeAdmin, '/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $cmpUser->id,
            'scope_mode' => 'custom',
            'platform_ids' => [],
            'store_ids' => [],
            'ad_account_ids' => [],
            'sku_list' => [],
            'campaign_ids' => [$cmp1002->id],
        ])->assertStatus(200);

        $cmpList = $this->getAs($cmpUser, '/api/v1/ads/campaigns?per_page=50')->assertStatus(200);
        $this->assertSame(1, (int) $cmpList->json('data.pagination.total'));
        $this->assertSame('CMP-ACME-1002', $cmpList->json('data.items.0.external_id'));

        $this->getAs($cmpUser, '/api/v1/ads/ad-groups?per_page=50')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 2);

        $this->getAs($cmpUser, "/api/v1/ads/campaigns/{$cmp1001->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getAs($cmpUser, "/api/v1/ads/campaigns/{$cmp1003->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // 4. Combined ad_account_ids + sku_list + campaign_ids intersection enforcement
        $comboUser = $this->createAcmeOperatorUser('combo-scope@acme.test', 'Combined Intersection Operator');
        $this->putAs($this->acmeAdmin, '/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $comboUser->id,
            'scope_mode' => 'custom',
            'ad_account_ids' => [$this->acc1001->id],
            'sku_list' => ['ACME-HM-001'],
            'campaign_ids' => [$cmp1002->id],
        ])->assertStatus(200);

        $this->getAs($comboUser, '/api/v1/ads/campaigns?per_page=50')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.external_id', 'CMP-ACME-1002');

        // Only AG-ACME-1002A contains ACME-HM-001 (AG-ACME-1002B in same campaign has ACME-HM-002/003 -> excluded!)
        $this->getAs($comboUser, '/api/v1/ads/ad-groups?per_page=50')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.external_id', 'AG-ACME-1002A');

        $this->getAs($comboUser, '/api/v1/ads/items?per_page=50')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.external_id', 'ITEM-ACME-05');

        $this->getAs($comboUser, '/api/v1/ads/keywords?per_page=50')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 3);

        // Disjoint intersection (WM-ACC-1002 + ACME-HM-001 which only exists on WM-ACC-1001) -> empty!
        $this->putAs($this->acmeAdmin, '/api/v1/iam/data-scopes', [
            'subject_type' => 'user',
            'subject_id' => $comboUser->id,
            'scope_mode' => 'custom',
            'ad_account_ids' => [$this->acc1002->id],
            'sku_list' => ['ACME-HM-001'],
            'campaign_ids' => [$cmp1002->id],
        ])->assertStatus(200);

        $this->getAs($comboUser, '/api/v1/ads/campaigns?per_page=50')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.total', 0);
        $this->getAs($comboUser, '/api/v1/dashboard/kpi')
            ->assertStatus(200)
            ->assertJsonPath('data.current.spend', '0.00');
    }

    private function createAcmeOperatorUser(string $email, string $name): User
    {
        /** @var User $user */
        $user = User::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $this->acme->id,
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'email_verified_at' => Carbon::now('UTC'),
            'is_platform_admin' => false,
            'status' => 'active',
        ]);

        app(TenantContext::class)->runInTenant((int) $this->acme->id, static function () use ($user): void {
            $user->syncRoles(['ad_operator']);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * @return list<list<string>>
     */
    private function parseCsvWithBom(string $raw): array
    {
        $withoutBom = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $lines = preg_split("/\r\n|\n|\r/", trim($withoutBom));
        if (! is_array($lines)) {
            return [];
        }

        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $parsed = str_getcsv($line);
            $rows[] = array_map(static fn (mixed $v): string => (string) ($v ?? ''), $parsed);
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('phase5-approval-scope-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $extraHeaders
     */
    private function jsonAs(User $user, string $method, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->json($method, $uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function getAs(User $user, string $uri, array $extraHeaders = []): TestResponse
    {
        return $this->get($uri, [...$this->authHeaders($user), ...$extraHeaders]);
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
    private function putAs(User $user, string $uri, array $data = [], array $extraHeaders = []): TestResponse
    {
        return $this->putJson($uri, $data, [...$this->authHeaders($user), ...$extraHeaders]);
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
