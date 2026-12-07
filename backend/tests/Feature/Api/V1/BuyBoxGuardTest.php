<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdEventAnnotation;
use App\Models\AdItem;
use App\Models\AuditLog;
use App\Models\CatalogProduct;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BuyBoxGuardTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $acme;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    private Store $wmUs3p;

    private Store $wmUs1p;

    private AdAccount $acc1001;

    private AdAccount $acc1002;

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
        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        $this->novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();

        $this->wmUs3p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-3P-01')->firstOrFail();
        $this->wmUs1p = Store::withoutGlobalScopes()->where('tenant_id', $this->acme->id)->where('code', 'WM-US-1P-01')->firstOrFail();

        $this->acc1001 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1001')->firstOrFail();
        $this->acc1002 = AdAccount::withoutGlobalScopes()->where('external_id', 'WM-ACC-1002')->firstOrFail();

        /** @var AccountRateLimiter $limiter */
        $limiter = app(AccountRateLimiter::class);
        foreach (AdAccount::withoutGlobalScopes()->pluck('id') as $accountId) {
            $limiter->reset((int) $accountId);
        }
    }

    public function test_stockout_and_lost_buy_box_auto_pause_record_audit_and_dashboard_annotations(): void
    {
        $prod1001 = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1001')->firstOrFail();
        $prod1002 = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1002')->firstOrFail();

        // Catalog index exposes active_ad_items_count & guard_paused_ad_items_count
        $listResp = $this->getJson('/api/v1/catalog/products?per_page=50', $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $row1001 = collect((array) $listResp->json('data.items'))->firstWhere('id', $prod1001->id);
        $this->assertNotNull($row1001);
        $this->assertSame(3, $row1001['active_ad_items_count']);
        $this->assertSame(0, $row1001['guard_paused_ad_items_count']);

        // 1. Simulate stockout on WM-ITEM-1001 with run_guard_now=true -> auto-pauses 3 linked items
        $stockoutResp = $this->patchJson("/api/v1/catalog/products/{$prod1001->id}/guard", [
            'stock_status' => 'out_of_stock',
            'inventory_qty' => 0,
            'run_guard_now' => true,
        ], $this->authHeaders($this->acmeOperator));

        $stockoutResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.stock_status', 'out_of_stock')
            ->assertJsonPath('data.active_ad_items_count', 0)
            ->assertJsonPath('data.guard_paused_ad_items_count', 3)
            ->assertJsonPath('data.guard_execution.checked_products', 1)
            ->assertJsonPath('data.guard_execution.paused_ad_items', 3)
            ->assertJsonPath('data.guard_execution.outcomes.0.action', 'paused')
            ->assertJsonPath('data.guard_execution.outcomes.0.reason_code', 'stockout');

        $linked1001 = AdItem::withoutGlobalScopes()->where('catalog_product_id', $prod1001->id)->get();
        $this->assertCount(3, $linked1001);
        foreach ($linked1001 as $item) {
            $this->assertSame('paused', $item->status);
            $this->assertTrue($item->paused_by_guard);
            $this->assertSame('synced', $item->sync_state);
        }

        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'automation')
                ->where('action', 'buybox_guard_pause')
                ->where('actor_type', 'system')
                ->exists(),
        );

        $stockoutAnno = AdEventAnnotation::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('event_type', 'stockout')
            ->where('title', 'like', '%ACME-HM-001%')
            ->first();
        $this->assertInstanceOf(AdEventAnnotation::class, $stockoutAnno);
        $this->assertSame((int) $prod1001->id, $stockoutAnno->detail['product_id'] ?? null);
        $this->assertSame('ACME-HM-001', $stockoutAnno->detail['sku'] ?? null);
        $this->assertSame('WM-ITEM-1001', $stockoutAnno->detail['item_id'] ?? null);
        $this->assertCount(3, (array) ($stockoutAnno->detail['affected_item_ids'] ?? []));

        // 2. Simulate lost Buy Box on WM-ITEM-1002 -> pauses ITEM-ACME-02 & ITEM-ACME-06 + lost_buy_box annotation
        $lostBbResp = $this->patchJson("/api/v1/catalog/products/{$prod1002->id}/guard", [
            'has_buy_box' => false,
            'run_guard_now' => true,
        ], $this->authHeaders($this->acmeOperator));

        $lostBbResp->assertStatus(200)
            ->assertJsonPath('data.has_buy_box', false)
            ->assertJsonPath('data.guard_execution.paused_ad_items', 2)
            ->assertJsonPath('data.guard_execution.outcomes.0.reason_code', 'lost_buy_box');

        $lostBbAnno = AdEventAnnotation::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('event_type', 'lost_buy_box')
            ->where('title', 'like', '%ACME-HM-002%')
            ->first();
        $this->assertInstanceOf(AdEventAnnotation::class, $lostBbAnno);

        // 3. Verify both annotations surface on /api/v1/dashboard/trends (EventAnnotationRecorder stores event_date in account timezone)
        $today = Carbon::now($this->acc1001->timezone ?: 'UTC')->format('Y-m-d');

        $trendsResp = $this->getJson(
            "/api/v1/dashboard/trends?date_from={$today}&date_to={$today}&granularity=day&event_types=stockout,lost_buy_box",
            $this->authHeaders($this->acmeAdmin),
        );
        $trendsResp->assertStatus(200);
        $titles = collect((array) $trendsResp->json('data.annotations'))->pluck('title')->all();
        $this->assertTrue(collect($titles)->contains(static fn (string $t): bool => str_contains($t, 'ACME-HM-001')));
        $this->assertTrue(collect($titles)->contains(static fn (string $t): bool => str_contains($t, 'ACME-HM-002')));
    }

    public function test_recovery_only_resumes_guard_paused_items_and_preserves_manual_pauses(): void
    {
        $prod1001 = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1001')->firstOrFail();
        $item01 = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-01')->firstOrFail();
        $item05 = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-05')->firstOrFail();
        $item08 = AdItem::withoutGlobalScopes()->where('external_id', 'ITEM-ACME-08')->firstOrFail();

        // Human manually pauses ITEM-ACME-01 via inline endpoint -> paused_by_guard = false
        $this->patchJson("/api/v1/ads/items/{$item01->id}/inline", [
            'field' => 'status',
            'value' => 'paused',
            'idempotency_key' => (string) Str::uuid(),
        ], $this->authHeaders($this->acmeOperator))->assertStatus(200)
            ->assertJsonPath('data.status', 'paused')
            ->assertJsonPath('data.paused_by_guard', false);

        // Trigger stockout guard on WM-ITEM-1001 -> pauses ITEM-ACME-05 and ITEM-ACME-08 with paused_by_guard=true
        $this->patchJson("/api/v1/catalog/products/{$prod1001->id}/guard", [
            'stock_status' => 'out_of_stock',
            'inventory_qty' => 0,
            'run_guard_now' => true,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(200)
            ->assertJsonPath('data.guard_execution.paused_ad_items', 2);

        $this->assertFalse((bool) $item01->fresh()?->paused_by_guard);
        $this->assertTrue((bool) $item05->fresh()?->paused_by_guard);
        $this->assertTrue((bool) $item08->fresh()?->paused_by_guard);

        // Human also touches ITEM-ACME-05 via batch pause -> explicitly clears paused_by_guard=false
        $this->postJson('/api/v1/ads/items/batch', [
            'ids' => [$item05->id],
            'action' => 'pause',
            'idempotency_key' => (string) Str::uuid(),
        ], $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $this->assertFalse((bool) $item05->fresh()?->paused_by_guard);

        // Restore WM-ITEM-1001 stock & Buy Box -> ONLY ITEM-ACME-08 (paused_by_guard=true) resumes; ITEM-ACME-01 & 05 stay paused!
        $restoreResp = $this->patchJson("/api/v1/catalog/products/{$prod1001->id}/guard", [
            'stock_status' => 'in_stock',
            'has_buy_box' => true,
            'inventory_qty' => 150,
            'run_guard_now' => true,
        ], $this->authHeaders($this->acmeOperator));

        $restoreResp->assertStatus(200)
            ->assertJsonPath('data.guard_execution.restored_ad_items', 1)
            ->assertJsonPath('data.guard_execution.skipped_manual_items', 2)
            ->assertJsonPath('data.guard_execution.outcomes.0.action', 'restored')
            ->assertJsonPath('data.active_ad_items_count', 1)
            ->assertJsonPath('data.guard_paused_ad_items_count', 0);

        $this->assertSame('paused', $item01->fresh()?->status);
        $this->assertFalse((bool) $item01->fresh()?->paused_by_guard);
        $this->assertSame('paused', $item05->fresh()?->status);
        $this->assertFalse((bool) $item05->fresh()?->paused_by_guard);
        $this->assertSame('enabled', $item08->fresh()?->status);
        $this->assertFalse((bool) $item08->fresh()?->paused_by_guard);

        // Verify rule_executed annotation was recorded and visible in dashboard trends (EventAnnotationRecorder stores event_date in account timezone)
        $today = Carbon::now($this->acc1001->timezone ?: 'UTC')->format('Y-m-d');

        $trendsResp = $this->getJson(
            "/api/v1/dashboard/trends?date_from={$today}&date_to={$today}&granularity=day&event_types=rule_executed",
            $this->authHeaders($this->acmeOperator),
        );
        $trendsResp->assertStatus(200);
        $titles = collect((array) $trendsResp->json('data.annotations'))->pluck('title')->all();
        $this->assertTrue(collect($titles)->contains(static fn (string $t): bool => str_contains($t, 'ACME-HM-001')));
    }

    public function test_disabled_guard_and_dry_run_patrol_leave_ad_items_untouched(): void
    {
        $prod1001 = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1001')->firstOrFail();
        $prod1002 = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1002')->firstOrFail();

        // Disable guard on WM-ITEM-1002 and mark out_of_stock
        $this->patchJson("/api/v1/catalog/products/{$prod1002->id}/guard", [
            'auto_pause_on_stockout' => false,
            'stock_status' => 'out_of_stock',
            'inventory_qty' => 0,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(200);

        $disabledPatrol = $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'product_ids' => [$prod1002->id],
            'dry_run' => false,
        ], $this->authHeaders($this->acmeOperator));
        $disabledPatrol->assertStatus(200)
            ->assertJsonPath('data.paused_ad_items', 0)
            ->assertJsonPath('data.outcomes.0.action', 'skipped')
            ->assertJsonPath('data.outcomes.0.reason_code', 'guard_disabled');

        // Enabled guard on WM-ITEM-1001 with stock_status = out_of_stock in DB, dry_run patrol leaves DB untouched
        $prod1001->forceFill(['stock_status' => 'out_of_stock', 'inventory_qty' => 0])->save();
        $auditBefore = AuditLog::withoutGlobalScope(AuditLogScope::class)->count();
        $annoBefore = AdEventAnnotation::withoutGlobalScopes()->count();

        $dryPatrol = $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'product_ids' => [$prod1001->id],
            'dry_run' => true,
        ], $this->authHeaders($this->acmeOperator));

        $dryPatrol->assertStatus(200)
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.paused_ad_items', 3)
            ->assertJsonPath('data.outcomes.0.action', 'paused')
            ->assertJsonPath('data.outcomes.0.dry_run', true);

        $this->assertSame(
            3,
            AdItem::withoutGlobalScopes()->where('catalog_product_id', $prod1001->id)->where('status', 'enabled')->count(),
        );
        $this->assertSame($auditBefore, AuditLog::withoutGlobalScope(AuditLogScope::class)->count());
        $this->assertSame($annoBefore, AdEventAnnotation::withoutGlobalScopes()->count());
    }

    public function test_patrol_multi_tenant_data_scope_rbac_and_artisan_command(): void
    {
        $prod1004 = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-1004')->firstOrFail();
        $prodUs1p = CatalogProduct::withoutGlobalScopes()->where('item_id', 'WM-ITEM-2001')->firstOrFail();
        $novaProd = CatalogProduct::withoutGlobalScopes()->where('item_id', 'NOVA-ITEM-4001')->firstOrFail();

        // Cross-tenant product -> 40401 (both directions)
        $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'product_ids' => [$novaProd->id],
            'dry_run' => false,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'product_ids' => [$prod1004->id],
            'dry_run' => false,
        ], $this->authHeaders($this->novaAdmin))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Out-of-scope store or product (WM-US-1P-01) -> 40301 for operator
        $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'store_id' => $this->wmUs1p->id,
            'dry_run' => true,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'product_ids' => [$prodUs1p->id],
            'dry_run' => true,
        ], $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Analyst cannot execute patrol or guard mutations -> 40301
        $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'store_id' => $this->wmUs3p->id,
            'dry_run' => false,
        ], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->patchJson("/api/v1/catalog/products/{$prod1004->id}/guard", [
            'auto_pause_on_stockout' => false,
        ], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // WM-ITEM-1004 is in WM-US-3P-01, but its AdItems belong to WM-ACC-1002 (outside operator's acc1001 scope)
        $prod1004->forceFill(['has_buy_box' => false])->save();
        $opPatrol = $this->postJson('/api/v1/catalog/products/guard/patrol', [
            'product_ids' => [$prod1004->id],
            'dry_run' => false,
        ], $this->authHeaders($this->acmeOperator));
        $opPatrol->assertStatus(200)->assertJsonPath('data.paused_ad_items', 0);
        $this->assertSame(
            2,
            AdItem::withoutGlobalScopes()->where('ad_account_id', $this->acc1002->id)->where('catalog_product_id', $prod1004->id)->where('status', 'enabled')->count(),
        );

        // Artisan CLI runs tenant-wide without user scope restriction -> pauses WM-ITEM-1004's acc1002 items
        $exitDry = Artisan::call('automation:buybox-patrol', ['--tenant' => 'acme_global', '--dry-run' => true]);
        $this->assertSame(0, $exitDry);
        $this->assertSame(
            2,
            AdItem::withoutGlobalScopes()->where('ad_account_id', $this->acc1002->id)->where('catalog_product_id', $prod1004->id)->where('status', 'enabled')->count(),
        );

        $exitLive = Artisan::call('automation:buybox-patrol', ['--tenant' => 'acme_global']);
        $this->assertSame(0, $exitLive);
        $this->assertSame(
            2,
            AdItem::withoutGlobalScopes()->where('ad_account_id', $this->acc1002->id)->where('catalog_product_id', $prod1004->id)->where('status', 'paused')->where('paused_by_guard', true)->count(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('buybox-guard-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }
}
