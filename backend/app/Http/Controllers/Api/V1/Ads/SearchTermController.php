<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Ads;

use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\Ads\AdRequestContext;
use App\Domain\Ads\SearchTermLoopService;
use App\Http\Controllers\Api\V1\Ads\Concerns\HandlesAdControllerHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ads\HarvestSearchTermsRequest;
use App\Http\Requests\Ads\NegateSearchTermsRequest;
use App\Http\Resources\Ads\AdKeywordResource;
use App\Http\Resources\Ads\AdNegativeKeywordResource;
use App\Http\Resources\Ads\SearchTermResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchTermController extends Controller
{
    use HandlesAdControllerHelpers;

    public function __construct(
        private readonly AdRequestContext $requestContext,
        private readonly SearchTermLoopService $searchTermLoopService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $window = $this->requestContext->resolveAttributionWindow($request);
        $displayCurrency = $this->requestContext->resolveDisplayCurrency($request);

        $filters = $request->only([
            'keyword',
            'platform_id',
            'store_id',
            'ad_account_id',
            'account_id',
            'account_type',
            'marketplace',
            'brand',
            'product_line',
            'owner_user_id',
            'campaign_id',
            'ad_group_id',
            'campaign_type',
            'targeting_type',
            'source_type',
            'harvested_status',
            'min_clicks',
            'min_spend',
            'min_orders',
            'date_from',
            'date_to',
            'sort_by',
            'sort_dir',
            'per_page',
            'page',
        ]);

        $result = $this->searchTermLoopService->list(
            filters: $filters,
            window: $window,
            displayCurrency: $displayCurrency,
        );

        return ApiResponse::success([
            'items' => SearchTermResource::collection($result['items'])->resolve($request),
            'pagination' => $result['pagination'],
        ]);
    }

    public function harvest(HarvestSearchTermsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $result = $this->searchTermLoopService->harvest(
                user: $user,
                payload: $request->validated(),
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        return ApiResponse::success([
            'processed' => $result['processed'],
            'created_count' => $result['created_count'],
            'skipped_count' => $result['skipped_count'],
            'created_keywords' => AdKeywordResource::collection($result['created_keywords'])->resolve($request),
        ]);
    }

    public function negate(NegateSearchTermsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $result = $this->searchTermLoopService->negate(
                user: $user,
                payload: $request->validated(),
                idempotencyKey: $this->requestContext->resolveIdempotencyKey($request),
                options: $this->buildSyncOptions($request, $this->requestContext),
            );
        } catch (IdempotencyConflictException $e) {
            return $this->conflictResponse($e);
        }

        return ApiResponse::success([
            'processed' => $result['processed'],
            'created_count' => $result['created_count'],
            'skipped_count' => $result['skipped_count'],
            'created_negative_keywords' => AdNegativeKeywordResource::collection($result['created_negative_keywords'])->resolve($request),
        ]);
    }
}
