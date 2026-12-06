<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Automation\DaypartingService;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdEventAnnotation;
use App\Models\AdGroup;
use App\Models\AdKeyword;
use App\Models\AuditLog;
use App\Models\DaypartingSchedule;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DaypartingScheduleTest extends TestCase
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
        foreach ([$this->acc1001->id, $this->acc1002->id, $this->acc1003->id] as $id) {
            $limiter->reset((int) $id);
        }
    }

    public function test_dayparting_crud_validation_duplicate_and_campaign_flag_sync(): void
    {
        $adminHeaders = $this->authHeaders($this->acmeAdmin);

        $cmp1003 = AdCampaign::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('external_id', 'CMP-ACME-1003')
            ->firstOrFail();

        $this->assertFalse((bool) ($cmp1003->extra_attributes['dayparting_enabled'] ?? false));

        // Reject unsupported timezone
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1003->id,
            'name' => 'Bad Timezone',
            'timezone' => 'Asia/Shanghai',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $this->buildUniformMatrix('1.0000'),
        ], $adminHeaders)
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Reject invalid matrix dimensions (only 6 days instead of 7)
        $badDays = array_slice($this->buildUniformMatrix('1.0000'), 0, 6);
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1003->id,
            'timezone' => 'America/Los_Angeles',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $badDays,
        ], $adminHeaders)
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Reject invalid row length (23 hours instead of 24)
        $badHours = $this->buildUniformMatrix('1.0000');
        $badHours[0] = array_slice($badHours[0], 0, 23);
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1003->id,
            'timezone' => 'America/Los_Angeles',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $badHours,
        ], $adminHeaders)
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Reject out-of-range multipliers (< 0.1000 and > 3.0000)
        $belowMin = $this->buildUniformMatrix('1.0000');
        $belowMin[2][14] = '0.0500';
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1003->id,
            'timezone' => 'America/Los_Angeles',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $belowMin,
        ], $adminHeaders)
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $aboveMax = $this->buildUniformMatrix('1.0000');
        $aboveMax[4][20] = '3.5000';
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1003->id,
            'timezone' => 'America/Los_Angeles',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $aboveMax,
        ], $adminHeaders)
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Accept weekday-keyed map ('mon'..'sun') and normalize cells to 4-decimal strings
        $weekdayMatrix = [];
        foreach (DaypartingService::WEEKDAYS as $dayKey) {
            $weekdayMatrix[$dayKey] = array_fill(0, 24, 1.25);
        }

        $createRes = $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1003->id,
            'name' => 'SB Dayparting Bid',
            'timezone' => 'America/Los_Angeles',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $weekdayMatrix,
            'is_enabled' => true,
        ], $adminHeaders);

        $createRes->assertStatus(201)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.campaign_id', $cmp1003->id)
            ->assertJsonPath('data.timezone', 'America/Los_Angeles')
            ->assertJsonPath('data.mode', 'bid_multiplier')
            ->assertJsonPath('data.hourly_matrix.0.0', '1.2500')
            ->assertJsonPath('data.is_enabled', true);

        $scheduleId = (int) $createRes->json('data.id');

        // Syncs dayparting_enabled = true while preserving existing multipliers
        $freshCmp1003 = $cmp1003->fresh();
        $this->assertNotNull($freshCmp1003);
        $this->assertTrue((bool) ($freshCmp1003->extra_attributes['dayparting_enabled'] ?? false));
        $this->assertArrayHasKey('placement_multipliers', $freshCmp1003->extra_attributes ?? []);

        // Duplicate (campaign_id, mode) returns 40901 conflict
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1003->id,
            'name' => 'Duplicate Mode',
            'timezone' => 'America/New_York',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $this->buildUniformMatrix('1.0000'),
        ], $adminHeaders)
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Index & Show
        $this->getJson('/api/v1/automation/dayparting?campaign_id='.$cmp1003->id, $adminHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.id', $scheduleId);

        $this->getJson("/api/v1/automation/dayparting/{$scheduleId}", $adminHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $scheduleId);

        // Disabling schedule syncs dayparting_enabled = false
        $this->putJson("/api/v1/automation/dayparting/{$scheduleId}", [
            'is_enabled' => false,
            'timezone' => 'America/New_York',
        ], $adminHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.timezone', 'America/New_York');

        $this->assertFalse((bool) ($cmp1003->fresh()?->extra_attributes['dayparting_enabled'] ?? true));

        // Re-enable then delete -> flag returns to false
        $this->putJson("/api/v1/automation/dayparting/{$scheduleId}", ['is_enabled' => true], $adminHeaders)
            ->assertStatus(200);
        $this->assertTrue((bool) ($cmp1003->fresh()?->extra_attributes['dayparting_enabled'] ?? false));

        $this->deleteJson("/api/v1/automation/dayparting/{$scheduleId}", [], $adminHeaders)
            ->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK);

        $this->assertFalse((bool) ($cmp1003->fresh()?->extra_attributes['dayparting_enabled'] ?? true));
    }

    public function test_dayparting_multitenancy_and_ad_data_scope_isolation(): void
    {
        // Seeded 1P schedule (WM-ACC-1003) and Nova schedule
        $onePSchedule = DaypartingSchedule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-dayparting-acme-1006-bid')
            ->firstOrFail();

        $novaSchedule = DaypartingSchedule::withoutGlobalScopes()
            ->where('tenant_id', $this->nova->id)
            ->where('seed_key', 'seed-dayparting-nova-2001-bid')
            ->firstOrFail();

        $cmp1006 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1006')->firstOrFail();

        // Operator (restricted to WM-ACC-1001) cannot view, update, apply, or delete 1P schedule -> 40301
        $this->getJson("/api/v1/automation/dayparting/{$onePSchedule->id}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->putJson("/api/v1/automation/dayparting/{$onePSchedule->id}", ['is_enabled' => true], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->postJson("/api/v1/automation/dayparting/{$onePSchedule->id}/apply", ['dry_run' => true], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Operator cannot create schedule on out-of-scope 1P campaign -> 40301
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1006->id,
            'timezone' => 'America/Los_Angeles',
            'mode' => 'budget_pacing',
            'hourly_matrix' => $this->buildUniformMatrix('1.0000'),
        ], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Operator index does not leak 1P or Nova schedules
        $opIndex = $this->getJson('/api/v1/automation/dayparting', $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $opIds = collect($opIndex->json('data.items'))->pluck('id')->all();
        $this->assertNotContains($onePSchedule->id, $opIds);
        $this->assertNotContains($novaSchedule->id, $opIds);

        // Cross-tenant access -> 40401
        $this->getJson("/api/v1/automation/dayparting/{$novaSchedule->id}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Analyst can view in-scope schedules, but gets 40301 on create/update/delete/apply
        $this->getJson('/api/v1/automation/dayparting', $this->authHeaders($this->acmeAnalyst))->assertStatus(200);

        $cmp1001 = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmp1001->id,
            'timezone' => 'America/Los_Angeles',
            'mode' => 'budget_pacing',
            'hourly_matrix' => $this->buildUniformMatrix('1.0000'),
        ], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $acme1001Sched = DaypartingSchedule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-dayparting-acme-1001-bid')
            ->firstOrFail();

        $this->postJson("/api/v1/automation/dayparting/{$acme1001Sched->id}/apply", ['dry_run' => true], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_apply_timezone_evaluation_bid_snapshot_clamping_and_same_hour_idempotency(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        // Use CMP-ACME-1002 (SP Manual under WM-ACC-1001) and CMP-ACME-1003 (SB Manual under WM-ACC-1001)
        $cmpSpManual = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1002')->firstOrFail();
        $cmpSbManual = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();

        // Seeded CMP-ACME-1001 (SP Auto) already has a bid_multiplier schedule; check SP Auto $0.2000 floor on it too
        $schedSpAuto = DaypartingSchedule::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-dayparting-acme-1001-bid')
            ->firstOrFail();

        $autoMatrix = $this->buildUniformMatrix('1.0000');
        $autoMatrix[0][10] = '0.1000'; // Mon 10:00 LA -> AG-ACME-1001A 0.75 * 0.10 = 0.075 -> clamped to SP Auto min 0.2000
        $schedSpAuto->forceFill(['hourly_matrix' => $autoMatrix, 'base_bid_snapshot' => null])->save();

        // 2026-12-07T18:30:00Z = 2026-12-07 10:30 PST (Mon, hour 10) in America/Los_Angeles
        // and 2026-12-07 13:30 EST (Mon, hour 13) in America/New_York
        $autoApply = $this->postJson("/api/v1/automation/dayparting/{$schedSpAuto->id}/apply", [
            'simulated_at' => '2026-12-07T18:30:00Z',
            'dry_run' => false,
        ], $opHeaders);

        $autoApply->assertStatus(200)
            ->assertJsonPath('data.timezone', 'America/Los_Angeles')
            ->assertJsonPath('data.day_of_week', 0)
            ->assertJsonPath('data.hour', 10)
            ->assertJsonPath('data.applied_hour', '2026-12-07T10@America/Los_Angeles')
            ->assertJsonPath('data.applied_multiplier', '0.1000')
            ->assertJsonPath('data.skipped', false);

        $agAuto = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1001A')->firstOrFail();
        $this->assertSame('0.2000', (string) $agAuto->default_bid);

        // SP Manual schedule in America/New_York: verify NY hour 13 selected for same UTC timestamp,
        // $0.3000 floor clamping, paused keyword skipped, and non-compounding base_bid_snapshot!
        $spManualMatrix = $this->buildUniformMatrix('1.0000');
        $spManualMatrix[0][13] = '0.2000'; // 1.1500 * 0.20 = 0.2300 -> clamped to SP Manual min 0.3000
        $spManualMatrix[0][14] = '2.0000'; // 1.1500 * 2.00 = 2.3000 (NOT 0.3000 * 2.00)

        $createSpManual = $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmpSpManual->id,
            'name' => 'SP Manual NY Bid',
            'timezone' => 'America/New_York',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $spManualMatrix,
        ], $opHeaders)->assertStatus(201);

        $schedSpManualId = (int) $createSpManual->json('data.id');

        $pausedKw = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-06')->firstOrFail();
        $pausedKwOriginalBid = (string) $pausedKw->bid;

        $spApply1 = $this->postJson("/api/v1/automation/dayparting/{$schedSpManualId}/apply", [
            'simulated_at' => '2026-12-07T18:30:00Z',
        ], $opHeaders);

        $spApply1->assertStatus(200)
            ->assertJsonPath('data.timezone', 'America/New_York')
            ->assertJsonPath('data.hour', 13)
            ->assertJsonPath('data.applied_hour', '2026-12-07T13@America/New_York')
            ->assertJsonPath('data.applied_multiplier', '0.2000')
            ->assertJsonPath('data.skipped', false);

        $agManual = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1002A')->firstOrFail();
        $kwManual = AdKeyword::withoutGlobalScopes()->where('external_id', 'KW-ACME-01')->firstOrFail();
        $this->assertSame('0.3000', (string) $agManual->default_bid);
        $this->assertSame('0.3000', (string) $kwManual->bid); // 1.35 * 0.20 = 0.27 -> clamped to 0.3000
        $this->assertSame($pausedKwOriginalBid, (string) $pausedKw->fresh()->bid); // paused untouched

        // Second apply for SAME hour without force -> skipped: true; no extra audit log
        $auditCountBeforeDup = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('module', 'automation')
            ->where('action', 'dayparting_bid_multiplier')
            ->count();

        $spApplyDup = $this->postJson("/api/v1/automation/dayparting/{$schedSpManualId}/apply", [
            'simulated_at' => '2026-12-07T18:45:00Z',
        ], $opHeaders);

        $spApplyDup->assertStatus(200)
            ->assertJsonPath('data.skipped', true)
            ->assertJsonPath('data.reason', 'already_applied_for_hour')
            ->assertJsonPath('data.affected_count', 0);

        $auditCountAfterDup = AuditLog::withoutGlobalScope(AuditLogScope::class)
            ->where('tenant_id', $this->acme->id)
            ->where('module', 'automation')
            ->where('action', 'dayparting_bid_multiplier')
            ->count();
        $this->assertSame($auditCountBeforeDup, $auditCountAfterDup);

        // Next hour (14 EST) applies 2.0000 against original base_bid_snapshot (1.15 * 2 = 2.3000, 1.35 * 2 = 2.7000)
        $this->postJson("/api/v1/automation/dayparting/{$schedSpManualId}/apply", [
            'simulated_at' => '2026-12-07T19:00:00Z',
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.applied_hour', '2026-12-07T14@America/New_York')
            ->assertJsonPath('data.applied_multiplier', '2.0000')
            ->assertJsonPath('data.skipped', false);

        $this->assertSame('2.3000', (string) $agManual->fresh()->default_bid);
        $this->assertSame('2.7000', (string) $kwManual->fresh()->bid);

        // SB campaign min bid floor ($0.5000)
        $sbMatrix = $this->buildUniformMatrix('1.0000');
        $sbMatrix[0][10] = '0.2000'; // AG-ACME-1003A 1.35 * 0.20 = 0.27 -> clamped to SB min 0.5000
        $createSb = $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmpSbManual->id,
            'timezone' => 'America/Los_Angeles',
            'mode' => 'bid_multiplier',
            'hourly_matrix' => $sbMatrix,
        ], $opHeaders)->assertStatus(201);

        $this->postJson('/api/v1/automation/dayparting/'.$createSb->json('data.id').'/apply', [
            'day_of_week' => 'mon',
            'hour' => 10,
        ], $opHeaders)->assertStatus(200);

        $agSb = AdGroup::withoutGlobalScopes()->where('external_id', 'AG-ACME-1003A')->firstOrFail();
        $this->assertSame('0.5000', (string) $agSb->default_bid);

        // Verify AuditLog (actor_type = 'rule') & AdEventAnnotation (event_type = 'rule_executed')
        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'automation')
                ->where('action', 'dayparting_bid_multiplier')
                ->where('actor_type', 'rule')
                ->where('auditable_id', $cmpSpManual->id)
                ->exists(),
        );

        $this->assertTrue(
            AdEventAnnotation::withoutGlobalScopes()
                ->where('tenant_id', $this->acme->id)
                ->where('account_id', $this->acc1001->id)
                ->where('entity_type', 'campaign')
                ->where('entity_id', $cmpSpManual->id)
                ->where('event_type', 'rule_executed')
                ->exists(),
        );
    }

    public function test_budget_pacing_clamping_to_min_floor_and_total_budget_and_artisan_command(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);

        $cmpSp = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1001')->firstOrFail();
        $cmpSp->forceFill(['daily_budget' => '40.00', 'total_budget' => '90.00'])->save();

        $matrix = $this->buildUniformMatrix('1.0000');
        $matrix[2][8] = '0.1000'; // 40 * 0.10 = 4.00 -> clamped up to SP min $10.00
        $matrix[2][9] = '3.0000'; // 40 * 3.00 = 120.00 -> clamped down to total_budget $90.00

        $createRes = $this->postJson('/api/v1/automation/dayparting', [
            'campaign_id' => $cmpSp->id,
            'name' => 'SP Auto Budget Pacing',
            'timezone' => 'America/Los_Angeles',
            'mode' => 'budget_pacing',
            'hourly_matrix' => $matrix,
        ], $opHeaders)->assertStatus(201);

        $schedId = (int) $createRes->json('data.id');
        $this->assertSame('40.00', $createRes->json('data.base_daily_budget'));

        // Dry run does not mutate campaign
        $this->postJson("/api/v1/automation/dayparting/{$schedId}/apply", [
            'day_of_week' => 2,
            'hour' => 8,
            'dry_run' => true,
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.after_daily_budget', '10.00');
        $this->assertSame('40.00', (string) $cmpSp->fresh()->daily_budget);

        // Apply Wed 08:00 -> clamped to $10.00 floor
        $this->postJson("/api/v1/automation/dayparting/{$schedId}/apply", [
            'day_of_week' => 'wed',
            'hour' => 8,
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.before_daily_budget', '40.00')
            ->assertJsonPath('data.after_daily_budget', '10.00')
            ->assertJsonPath('data.budget_clamped', true);
        $this->assertSame('10.00', (string) $cmpSp->fresh()->daily_budget);

        // Apply Wed 09:00 -> 40.00 * 3.00 = 120.00 -> clamped to total_budget 90.00
        $this->postJson("/api/v1/automation/dayparting/{$schedId}/apply", [
            'day_of_week' => 'wed',
            'hour' => 9,
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.before_daily_budget', '10.00')
            ->assertJsonPath('data.after_daily_budget', '90.00')
            ->assertJsonPath('data.budget_clamped', true);
        $this->assertSame('90.00', (string) $cmpSp->fresh()->daily_budget);

        // Also test clamping of out-of-range cell already stored directly in DB
        $dbOutOfBounds = $this->buildUniformMatrix('1.0000');
        $dbOutOfBounds[3][11] = '5.0000';
        DaypartingSchedule::withoutGlobalScopes()->where('id', $schedId)->update([
            'hourly_matrix' => json_encode($dbOutOfBounds, JSON_THROW_ON_ERROR),
        ]);

        $this->postJson("/api/v1/automation/dayparting/{$schedId}/apply", [
            'day_of_week' => 3,
            'hour' => 11,
            'dry_run' => true,
        ], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.raw_multiplier', '5.0000')
            ->assertJsonPath('data.applied_multiplier', '3.0000')
            ->assertJsonPath('data.clamped', true);

        // Artisan command execution
        $exitDry = Artisan::call('automation:run-dayparting', [
            '--tenant' => 'acme_global',
            '--dry-run' => true,
        ]);
        $this->assertSame(0, $exitDry);

        $exitReal = Artisan::call('automation:run-dayparting', [
            '--tenant' => (string) $this->acme->id,
        ]);
        $this->assertSame(0, $exitReal);
    }

    /**
     * @return list<list<string>>
     */
    private function buildUniformMatrix(string $value): array
    {
        $matrix = [];
        for ($day = 0; $day < 7; $day++) {
            $matrix[] = array_fill(0, 24, $value);
        }

        return $matrix;
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user, ?int $tenantId = null): array
    {
        $this->app['auth']->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[$user->id])) {
            $this->tokenCache[$user->id] = $user->createToken('dayparting-feature-test')->plainTextToken;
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
