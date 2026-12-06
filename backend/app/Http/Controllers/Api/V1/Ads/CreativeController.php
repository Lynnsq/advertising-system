<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Ads;

use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\Ads\AdRequestContext;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Ads\CreativeReviewService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\Ads\Concerns\HandlesAdControllerHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ads\MockReviewCreativeRequest;
use App\Http\Requests\Ads\StoreCreativeRequest;
use App\Http\Requests\Ads\UpdateCreativeRequest;
use App\Http\Resources\Ads\AdCreativeResource;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdCreative;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreativeController extends Controller
{
    use HandlesAdControllerHelpers;

    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'id',
        'name',
        'creative_type',
        'review_status',
        'submitted_at',
        'reviewed_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly AdRequestContext $requestContext,
        private readonly CreativeReviewService $reviewService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AdCreative::query()->with(['adAccount', 'campaign']);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('name', 'like', $term)
                    ->orWhere('headline', 'like', $term)
                    ->orWhere('brand_name', 'like', $term);
            });
        }

        $adAccountId = $request->query('ad_account_id') ?? $request->query('account_id');
        if (is_numeric($adAccountId) && (int) $adAccountId > 0) {
            $query->where('ad_account_id', (int) $adAccountId);
        }

        $campaignId = $request->query('campaign_id');
        if (is_numeric($campaignId) && (int) $campaignId > 0) {
            $query->where('campaign_id', (int) $campaignId);
        }

        $creativeType = $request->query('creative_type');
        if (is_string($creativeType) && trim($creativeType) !== '') {
            $query->where('creative_type', strtolower(trim($creativeType)));
        }

        $reviewStatus = $request->query('review_status');
        if (is_string($reviewStatus) && trim($reviewStatus) !== '') {
            $query->where('review_status', strtolower(trim($reviewStatus)));
        }

        $this->applyAccountRelationFilters($query, $request);

        $rawSortBy = is_string($request->query('sort_by')) ? trim((string) $request->query('sort_by')) : '';
        $sortBy = in_array($rawSortBy, self::SORTABLE_COLUMNS, true) ? $rawSortBy : 'id';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'desc'
            ? 'desc'
            : 'asc';

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy("ad_creatives.{$sortBy}", $sortDir)->paginate($perPage);

        return ApiResponse::success([
            'items' => AdCreativeResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreCreativeRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $adAccountId = (int) $validated['ad_account_id'];
        $adAccount = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdAccount => AdAccount::query()->find($adAccountId),
        );

        if (! $adAccount instanceof AdAccount) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad account does not belong to current tenant', 422);
        }

        if (! $this->scopeGuard->allowsAdAccount($user, $adAccount)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        $campaignId = isset($validated['campaign_id']) && $validated['campaign_id'] !== null
            ? (int) $validated['campaign_id']
            : null;

        if ($campaignId !== null) {
            $campaign = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdCampaign => AdCampaign::query()->find($campaignId),
            );

            if (! $campaign instanceof AdCampaign) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected campaign does not belong to current tenant', 422);
            }

            if ((int) $campaign->ad_account_id !== $adAccountId) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected campaign does not belong to selected ad account', 422);
            }

            if (! $this->scopeGuard->allowsCampaign($user, $campaign)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $specEval = $this->reviewService->evaluateSpecs([
            'creative_type' => $validated['creative_type'],
            'name' => $validated['name'],
            'headline' => $validated['headline'] ?? null,
            'brand_name' => $validated['brand_name'] ?? null,
            'logo_url' => $validated['logo_url'] ?? null,
            'media_url' => $validated['media_url'] ?? null,
            'click_url' => $validated['click_url'] ?? null,
            'media_meta' => $validated['media_meta'] ?? [],
        ]);

        $creative = AdCreative::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => $adAccountId,
            'campaign_id' => $campaignId,
            'creative_type' => $validated['creative_type'],
            'name' => $validated['name'],
            'headline' => $validated['headline'] ?? null,
            'brand_name' => $validated['brand_name'] ?? null,
            'logo_url' => $validated['logo_url'] ?? null,
            'media_url' => $validated['media_url'] ?? null,
            'media_meta' => $specEval['normalized_media_meta'],
            'click_url' => $validated['click_url'] ?? null,
            'review_status' => 'draft',
            'rejection_reason' => null,
            'submitted_at' => null,
            'reviewed_at' => null,
        ]);

        $fresh = $creative->fresh(['adAccount', 'campaign']) ?? $creative;

        $this->auditLogger->log(
            module: 'ads',
            action: 'create_creative',
            auditableType: AdCreative::class,
            auditableId: (int) $fresh->id,
            before: null,
            after: $fresh->toArray(),
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success(
            (new AdCreativeResource($fresh))->resolve($request),
            'ok',
            201,
        );
    }

    public function show(Request $request, string $creative): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCreative($user, $creative);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new AdCreativeResource($resolved))->resolve($request));
    }

    public function update(UpdateCreativeRequest $request, string $creative): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCreative($user, $creative);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        if (in_array($resolved->review_status, ['pending_review', 'approved'], true)) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                sprintf('Cannot modify creative while review status is "%s".', $resolved->review_status),
                409,
            );
        }

        $validated = $request->validated();

        $effectiveAccountId = (int) $resolved->ad_account_id;
        if (array_key_exists('ad_account_id', $validated) && (int) $validated['ad_account_id'] !== $effectiveAccountId) {
            $newAccountId = (int) $validated['ad_account_id'];
            $newAccount = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdAccount => AdAccount::query()->find($newAccountId),
            );
            if (! $newAccount instanceof AdAccount) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected ad account does not belong to current tenant', 422);
            }
            if (! $this->scopeGuard->allowsAdAccount($user, $newAccount)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
            $effectiveAccountId = $newAccountId;
        }

        $effectiveCampaignId = array_key_exists('campaign_id', $validated)
            ? ($validated['campaign_id'] !== null ? (int) $validated['campaign_id'] : null)
            : ($resolved->campaign_id !== null ? (int) $resolved->campaign_id : null);

        if ($effectiveCampaignId !== null) {
            $campaign = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdCampaign => AdCampaign::query()->find($effectiveCampaignId),
            );
            if (! $campaign instanceof AdCampaign) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected campaign does not belong to current tenant', 422);
            }
            if ((int) $campaign->ad_account_id !== $effectiveAccountId) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected campaign does not belong to selected ad account', 422);
            }
            if (! $this->scopeGuard->allowsCampaign($user, $campaign)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        $before = $resolved->toArray();
        $wasRejected = $resolved->review_status === 'rejected';
        $previousRejectionReason = $resolved->rejection_reason;

        $existingMeta = is_array($resolved->media_meta) ? $resolved->media_meta : [];
        if (array_key_exists('media_meta', $validated)) {
            $mergedMeta = is_array($validated['media_meta'])
                ? [...$existingMeta, ...$validated['media_meta']]
                : [];
        } else {
            $mergedMeta = $existingMeta;
        }

        if ($wasRejected && is_string($previousRejectionReason) && trim($previousRejectionReason) !== '') {
            $mergedMeta['last_rejection_reason'] = trim($previousRejectionReason);
        } elseif (isset($existingMeta['last_rejection_reason']) && ! array_key_exists('last_rejection_reason', $mergedMeta)) {
            $mergedMeta['last_rejection_reason'] = $existingMeta['last_rejection_reason'];
        }

        $candidateAttributes = [
            'ad_account_id' => $effectiveAccountId,
            'campaign_id' => $effectiveCampaignId,
            'creative_type' => $validated['creative_type'] ?? $resolved->creative_type,
            'name' => $validated['name'] ?? $resolved->name,
            'headline' => array_key_exists('headline', $validated) ? $validated['headline'] : $resolved->headline,
            'brand_name' => array_key_exists('brand_name', $validated) ? $validated['brand_name'] : $resolved->brand_name,
            'logo_url' => array_key_exists('logo_url', $validated) ? $validated['logo_url'] : $resolved->logo_url,
            'media_url' => array_key_exists('media_url', $validated) ? $validated['media_url'] : $resolved->media_url,
            'click_url' => array_key_exists('click_url', $validated) ? $validated['click_url'] : $resolved->click_url,
            'media_meta' => $mergedMeta,
        ];

        $specEval = $this->reviewService->evaluateSpecs($candidateAttributes);

        $updates = [
            ...$candidateAttributes,
            'media_meta' => $specEval['normalized_media_meta'],
        ];

        if ($wasRejected) {
            $updates['review_status'] = 'draft';
            $updates['rejection_reason'] = null;
        }

        $resolved->forceFill($updates)->save();

        /** @var AdCreative $fresh */
        $fresh = $resolved->fresh(['adAccount', 'campaign']) ?? $resolved;

        $this->auditLogger->log(
            module: 'ads',
            action: 'update_creative',
            auditableType: AdCreative::class,
            auditableId: (int) $fresh->id,
            before: $before,
            after: $fresh->toArray(),
            actorType: 'human',
            executionStatus: 'success',
            tenantId: (int) $fresh->tenant_id,
            actor: $user,
        );

        return ApiResponse::success((new AdCreativeResource($fresh))->resolve($request));
    }

    public function destroy(Request $request, string $creative): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCreative($user, $creative);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;

        $resolved->delete();

        $this->auditLogger->log(
            module: 'ads',
            action: 'delete_creative',
            auditableType: AdCreative::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            executionStatus: 'success',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function submit(Request $request, string $creative): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCreative($user, $creative);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        try {
            $submitted = $this->reviewService->submit(
                creative: $resolved,
                actor: $user,
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        } catch (PlatformRateLimitException $e) {
            return ApiResponse::error(ApiResponse::CODE_RATE_LIMITED, $e->getMessage(), 429);
        } catch (PlatformSyncException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success((new AdCreativeResource($submitted))->resolve($request));
    }

    public function mockReview(MockReviewCreativeRequest $request, string $creative): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedCreative($user, $creative);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();

        $reviewed = $this->reviewService->mockReview(
            creative: $resolved,
            actor: $user,
            decision: (string) $validated['decision'],
            rejectionReason: isset($validated['rejection_reason']) ? (string) $validated['rejection_reason'] : null,
        );

        return ApiResponse::success((new AdCreativeResource($reviewed))->resolve($request));
    }

    private function findScopedCreative(User $user, string $rawCreativeId): AdCreative|JsonResponse
    {
        return $this->findScopedModel(
            user: $user,
            rawId: $rawCreativeId,
            modelClass: AdCreative::class,
            relations: ['adAccount', 'campaign'],
            scopeCheck: fn (User $u, AdCreative $c): bool => $this->scopeGuard->allowsAdCreative($u, $c),
            dataScopeResolver: $this->dataScopeResolver,
            notFoundMessage: 'Creative not found',
        );
    }
}
