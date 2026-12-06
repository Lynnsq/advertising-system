<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\AuditLog;
use App\Models\Scopes\AuditLogScope;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdCreativesReviewTest extends TestCase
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

    public function test_creatives_crud_dss_display_enum_multitenancy_and_ad_data_scope(): void
    {
        // Create dss_display creative without Phase 5 endpoints
        $dssCreate = $this->postJson('/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => null,
            'creative_type' => 'dss_display',
            'name' => 'DSS Placeholder Display Creative',
            'headline' => 'Acme Sleep Collection',
            'brand_name' => 'Acme Home',
            'media_url' => 'https://cdn.acmecommerce.example/creatives/dss-300x250.png',
            'click_url' => 'https://www.walmart.com/brand/acme-home',
            'media_meta' => [
                'width' => 300,
                'height' => 250,
                'file_size_kb' => 120,
                'format' => 'png',
            ],
        ], $this->authHeaders($this->acmeOperator));

        $dssCreate->assertStatus(201)
            ->assertJsonPath('data.creative_type', 'dss_display')
            ->assertJsonPath('data.review_status', 'draft')
            ->assertJsonPath('data.spec_valid', true);

        $dssId = (int) $dssCreate->json('data.id');

        // Read, update, delete on own creative
        $this->getJson("/api/v1/ads/creatives/{$dssId}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(200)
            ->assertJsonPath('data.id', $dssId);

        $this->putJson("/api/v1/ads/creatives/{$dssId}", [
            'name' => 'DSS Display Updated',
        ], $this->authHeaders($this->acmeOperator))
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'DSS Display Updated');

        $this->deleteJson("/api/v1/ads/creatives/{$dssId}", [], $this->authHeaders($this->acmeOperator))
            ->assertStatus(200);

        // Seeded 1P creative (WM-ACC-1003) and Nova creative isolation
        $onePCreative = AdCreative::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-creative-acme-1p-approved')
            ->firstOrFail();

        $novaCreative = AdCreative::withoutGlobalScopes()
            ->where('tenant_id', $this->nova->id)
            ->where('seed_key', 'seed-creative-nova-sv-approved')
            ->firstOrFail();

        // Operator (restricted to WM-ACC-1001) gets 40301 on 1P creative and cannot create on WM-ACC-1003
        $this->getJson("/api/v1/ads/creatives/{$onePCreative->id}", $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->postJson('/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1003->id,
            'creative_type' => 'sb_banner',
            'name' => 'Out-of-scope 1P Attempt',
        ], $this->authHeaders($this->acmeOperator))
            ->assertStatus(403)
            ->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $opListIds = collect($this->getJson('/api/v1/ads/creatives', $this->authHeaders($this->acmeOperator))->assertStatus(200)->json('data.items'))
            ->pluck('id')->all();
        $this->assertNotContains($onePCreative->id, $opListIds);
        $this->assertNotContains($novaCreative->id, $opListIds);

        // Cross-tenant access -> 40401
        $this->getJson("/api/v1/ads/creatives/{$novaCreative->id}", $this->authHeaders($this->acmeAdmin))
            ->assertStatus(404)
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        // Analyst can list/view (200) but gets 40301 on create/update/delete/submit/mock-review
        $this->getJson('/api/v1/ads/creatives', $this->authHeaders($this->acmeAnalyst))->assertStatus(200);

        $draftCreative = AdCreative::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-creative-acme-sv-draft')
            ->firstOrFail();

        $this->postJson('/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1001->id,
            'creative_type' => 'sb_banner',
            'name' => 'Analyst Denied',
        ], $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->putJson("/api/v1/ads/creatives/{$draftCreative->id}", ['name' => 'Denied'], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->deleteJson("/api/v1/ads/creatives/{$draftCreative->id}", [], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->postJson("/api/v1/ads/creatives/{$draftCreative->id}/submit", [], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $pendingCreative = AdCreative::withoutGlobalScopes()
            ->where('tenant_id', $this->acme->id)
            ->where('seed_key', 'seed-creative-acme-sv-pending')
            ->firstOrFail();

        $this->postJson("/api/v1/ads/creatives/{$pendingCreative->id}/mock-review", ['decision' => 'approved'], $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
    }

    public function test_pre_submission_spec_validation_blocks_invalid_sb_banner_and_sv_video(): void
    {
        $cmpSb = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();
        $cmpSv = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1005')->firstOrFail();

        // 1. Invalid SB banner (prohibited #1 claim, >45 char headline, <1200x628 resolution, non-https URL)
        $badSbRes = $this->postJson('/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => $cmpSb->id,
            'creative_type' => 'sb_banner',
            'name' => 'Invalid SB Banner',
            'headline' => '#1 Best Seller Ergonomic Cooling Pillow That Exceeds Forty Five Chars',
            'brand_name' => 'Acme Home',
            'logo_url' => 'http://insecure.example/logo.png',
            'media_url' => 'https://cdn.acmecommerce.example/banner-small.png',
            'click_url' => 'https://www.walmart.com/brand/acme-home',
            'media_meta' => [
                'width' => 800,
                'height' => 400,
                'file_size_kb' => 420,
                'format' => 'png',
            ],
        ], $this->authHeaders($this->acmeOperator));

        $badSbRes->assertStatus(201)
            ->assertJsonPath('data.review_status', 'draft')
            ->assertJsonPath('data.spec_valid', false)
            ->assertJsonPath('data.media_meta.spec_passed', false);

        $sbChecksByKey = collect($badSbRes->json('data.spec_checks'))->keyBy('key');
        $this->assertFalse((bool) $sbChecksByKey->get('prohibited_claims')['passed']);
        $this->assertFalse((bool) $sbChecksByKey->get('headline_length')['passed']);
        $this->assertFalse((bool) $sbChecksByKey->get('https_urls')['passed']);
        $this->assertFalse((bool) $sbChecksByKey->get('resolution')['passed']);

        $badSbId = (int) $badSbRes->json('data.id');

        // Submit blocked with 422 (40001)
        $this->postJson("/api/v1/ads/creatives/{$badSbId}/submit", [], $this->authHeaders($this->acmeOperator))
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        $this->assertSame('draft', AdCreative::withoutGlobalScopes()->findOrFail($badSbId)->review_status);

        // 2. Invalid SV video (duration < 6s, non-16:9 aspect ratio, < 720p resolution)
        $badSvShort = $this->postJson('/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1002->id,
            'campaign_id' => $cmpSv->id,
            'creative_type' => 'sv_video',
            'name' => 'Invalid SV Short Video',
            'headline' => 'Air Fryer Oven Showcase',
            'brand_name' => 'Acme Kitchen',
            'logo_url' => 'https://cdn.acmecommerce.example/logo.png',
            'media_url' => 'https://cdn.acmecommerce.example/video-480p.mp4',
            'click_url' => 'https://www.walmart.com/ip/acme-air-fryer/1004',
            'media_meta' => [
                'width' => 640,
                'height' => 480,
                'duration_sec' => 3,
                'file_size_kb' => 8000,
                'format' => 'mp4',
            ],
        ], $this->authHeaders($this->acmeAdmin));

        $badSvShort->assertStatus(201)
            ->assertJsonPath('data.spec_valid', false);

        $svChecks = collect($badSvShort->json('data.spec_checks'))->keyBy('key');
        $this->assertFalse((bool) $svChecks->get('resolution')['passed']);
        $this->assertFalse((bool) $svChecks->get('aspect_ratio')['passed']);
        $this->assertFalse((bool) $svChecks->get('duration')['passed']);

        $badSvId = (int) $badSvShort->json('data.id');

        $this->postJson("/api/v1/ads/creatives/{$badSvId}/submit", [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Duration > 45s also blocked
        $this->putJson("/api/v1/ads/creatives/{$badSvId}", [
            'media_meta' => [
                'width' => 1280,
                'height' => 720,
                'duration_sec' => 52,
                'file_size_kb' => 15000,
                'format' => 'mp4',
            ],
        ], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(200)
            ->assertJsonPath('data.spec_valid', false);

        $this->postJson("/api/v1/ads/creatives/{$badSvId}/submit", [], $this->authHeaders($this->acmeAdmin))
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);
    }

    public function test_full_creative_review_lifecycle_conflicts_rejection_reset_and_approval(): void
    {
        $opHeaders = $this->authHeaders($this->acmeOperator);
        $cmpSb = AdCampaign::withoutGlobalScopes()->where('external_id', 'CMP-ACME-1003')->firstOrFail();

        // 1. Create valid SB banner draft
        $createRes = $this->postJson('/api/v1/ads/creatives', [
            'ad_account_id' => $this->acc1001->id,
            'campaign_id' => $cmpSb->id,
            'creative_type' => 'sb_banner',
            'name' => 'Lifecycle Valid SB Banner',
            'headline' => 'Ergonomic Memory Foam Sleep Comfort',
            'brand_name' => 'Acme Home',
            'logo_url' => 'https://cdn.acmecommerce.example/assets/acme-logo.png',
            'media_url' => 'https://cdn.acmecommerce.example/creatives/sb-hero-1200x628.png',
            'click_url' => 'https://www.walmart.com/brand/acme-home',
            'media_meta' => [
                'width' => 1200,
                'height' => 628,
                'file_size_kb' => 520,
                'format' => 'png',
            ],
        ], $opHeaders);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.review_status', 'draft')
            ->assertJsonPath('data.spec_valid', true);

        $creativeId = (int) $createRes->json('data.id');

        // 2. Submit draft -> pending_review + submitted_at + AuditLog (submit_creative)
        $submitRes = $this->postJson("/api/v1/ads/creatives/{$creativeId}/submit", [], $opHeaders);

        $submitRes->assertStatus(200)
            ->assertJsonPath('data.review_status', 'pending_review');
        $this->assertNotNull($submitRes->json('data.submitted_at'));

        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'ads')
                ->where('action', 'submit_creative')
                ->where('auditable_id', $creativeId)
                ->where('execution_status', 'success')
                ->exists(),
        );

        // 3. Duplicate submit or PUT while pending_review -> 40901
        $this->postJson("/api/v1/ads/creatives/{$creativeId}/submit", [], $opHeaders)
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        $this->putJson("/api/v1/ads/creatives/{$creativeId}", [
            'headline' => 'Attempted Edit While Pending',
        ], $opHeaders)
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // 4. Mock review reject without rejection_reason -> 422
        $this->postJson("/api/v1/ads/creatives/{$creativeId}/mock-review", [
            'decision' => 'rejected',
        ], $opHeaders)
            ->assertStatus(422)
            ->assertJsonPath('code', ApiResponse::CODE_VALIDATION_ERROR);

        // Mock review reject with rejection_reason -> rejected + reviewed_at + AuditLog external_sync
        $rejectReason = 'Logo padding slightly tight on right edge.';
        $rejectRes = $this->postJson("/api/v1/ads/creatives/{$creativeId}/mock-review", [
            'decision' => 'rejected',
            'rejection_reason' => $rejectReason,
        ], $opHeaders);

        $rejectRes->assertStatus(200)
            ->assertJsonPath('data.review_status', 'rejected')
            ->assertJsonPath('data.rejection_reason', $rejectReason);
        $this->assertNotNull($rejectRes->json('data.reviewed_at'));

        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'ads')
                ->where('action', 'mock_review_creative_rejected')
                ->where('actor_type', 'external_sync')
                ->where('auditable_id', $creativeId)
                ->exists(),
        );

        // 5. Direct submit while rejected -> 40901
        $this->postJson("/api/v1/ads/creatives/{$creativeId}/submit", [], $opHeaders)
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // 6. PUT on rejected resets review_status to draft and preserves media_meta.last_rejection_reason
        $fixRes = $this->putJson("/api/v1/ads/creatives/{$creativeId}", [
            'headline' => 'Updated Cooling Memory Foam Comfort',
            'media_url' => 'https://cdn.acmecommerce.example/creatives/sb-hero-v2-1200x628.png',
        ], $opHeaders);

        $fixRes->assertStatus(200)
            ->assertJsonPath('data.review_status', 'draft')
            ->assertJsonPath('data.rejection_reason', null)
            ->assertJsonPath('data.media_meta.last_rejection_reason', $rejectReason)
            ->assertJsonPath('data.spec_valid', true);

        // 7. Resubmit -> pending_review -> mock-review approved -> approved -> PUT returns 40901
        $this->postJson("/api/v1/ads/creatives/{$creativeId}/submit", [], $opHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.review_status', 'pending_review');

        $approveRes = $this->postJson("/api/v1/ads/creatives/{$creativeId}/mock-review", [
            'decision' => 'approved',
        ], $opHeaders);

        $approveRes->assertStatus(200)
            ->assertJsonPath('data.review_status', 'approved')
            ->assertJsonPath('data.rejection_reason', null);

        $this->assertTrue(
            AuditLog::withoutGlobalScope(AuditLogScope::class)
                ->where('tenant_id', $this->acme->id)
                ->where('module', 'ads')
                ->where('action', 'mock_review_creative_approved')
                ->where('actor_type', 'external_sync')
                ->where('auditable_id', $creativeId)
                ->exists(),
        );

        $this->putJson("/api/v1/ads/creatives/{$creativeId}", [
            'name' => 'Cannot Edit Approved',
        ], $opHeaders)
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        $this->postJson("/api/v1/ads/creatives/{$creativeId}/submit", [], $opHeaders)
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user, ?int $tenantId = null): array
    {
        $this->app['auth']->forgetGuards();
        app(TenantContext::class)->reset();

        if (! isset($this->tokenCache[$user->id])) {
            $this->tokenCache[$user->id] = $user->createToken('creatives-feature-test')->plainTextToken;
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
