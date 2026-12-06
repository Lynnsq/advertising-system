<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Domain\Ads\AdRequestContext;
use App\Domain\Analytics\AnalyticsExplorerService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Analytics\AnalyticsDrilldownRequest;
use App\Http\Requests\Analytics\AnalyticsFunnelRequest;
use App\Http\Requests\Analytics\AnalyticsPlacementsRequest;
use App\Http\Requests\Analytics\AnalyticsQuadrantRequest;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly AdRequestContext $requestContext,
        private readonly AnalyticsExplorerService $explorerService,
    ) {}

    public function drilldown(AnalyticsDrilldownRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $criteria = $request->toCriteria($this->requestContext);

        $level = isset($validated['level']) && is_string($validated['level'])
            ? $validated['level']
            : 'platform';
        $sortBy = isset($validated['sort_by']) && is_string($validated['sort_by'])
            ? $validated['sort_by']
            : 'spend';
        $sortDir = isset($validated['sort_dir']) && is_string($validated['sort_dir'])
            ? $validated['sort_dir']
            : 'desc';
        $keyword = isset($validated['keyword']) && is_string($validated['keyword'])
            ? $validated['keyword']
            : null;
        $page = isset($validated['page']) ? (int) $validated['page'] : 1;
        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : 50;

        try {
            $payload = $this->explorerService->drilldown(
                user: $user,
                filters: $criteria,
                level: $level,
                sortBy: $sortBy,
                sortDir: $sortDir,
                keyword: $keyword,
                page: $page,
                perPage: $perPage,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($payload);
    }

    public function placements(AnalyticsPlacementsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $criteria = $request->toCriteria($this->requestContext);

        try {
            $payload = $this->explorerService->placements($user, $criteria);
        } catch (RuntimeException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($payload);
    }

    public function quadrant(AnalyticsQuadrantRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $criteria = $request->toCriteria($this->requestContext);

        $entityType = isset($validated['entity_type']) && is_string($validated['entity_type'])
            ? $validated['entity_type']
            : 'campaign';
        $mode = isset($validated['mode']) && is_string($validated['mode'])
            ? $validated['mode']
            : 'spend_roas';
        $xMetric = isset($validated['x_metric']) && is_string($validated['x_metric'])
            ? $validated['x_metric']
            : null;
        $yMetric = isset($validated['y_metric']) && is_string($validated['y_metric'])
            ? $validated['y_metric']
            : null;
        $xBenchmark = isset($validated['x_benchmark']) && is_numeric($validated['x_benchmark'])
            ? (string) $validated['x_benchmark']
            : null;
        $yBenchmark = isset($validated['y_benchmark']) && is_numeric($validated['y_benchmark'])
            ? (string) $validated['y_benchmark']
            : null;
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 100;

        try {
            $payload = $this->explorerService->quadrant(
                user: $user,
                filters: $criteria,
                entityType: $entityType,
                mode: $mode,
                xMetricOverride: $xMetric,
                yMetricOverride: $yMetric,
                xBenchmarkOverride: $xBenchmark,
                yBenchmarkOverride: $yBenchmark,
                limit: $limit,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($payload);
    }

    public function funnel(AnalyticsFunnelRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $criteria = $request->toCriteria($this->requestContext);

        try {
            $payload = $this->explorerService->funnel($user, $criteria);
        } catch (RuntimeException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($payload);
    }
}
