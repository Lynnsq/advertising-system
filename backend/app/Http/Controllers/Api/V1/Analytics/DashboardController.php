<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Domain\Ads\AdRequestContext;
use App\Domain\Analytics\DashboardAnalyticsService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Analytics\DashboardKpiRequest;
use App\Http\Requests\Analytics\DashboardTrendsRequest;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class DashboardController extends Controller
{
    public function __construct(
        private readonly AdRequestContext $requestContext,
        private readonly DashboardAnalyticsService $dashboardService,
    ) {}

    public function kpi(DashboardKpiRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $criteria = $request->toCriteria($this->requestContext);

        try {
            $payload = $this->dashboardService->kpi($user, $criteria);
        } catch (RuntimeException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($payload);
    }

    public function trends(DashboardTrendsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $criteria = $request->toCriteria($this->requestContext);

        $granularity = isset($validated['granularity']) && is_string($validated['granularity'])
            ? $validated['granularity']
            : 'day';
        $compare = (bool) ($validated['compare'] ?? false);
        /** @var list<string> $eventTypes */
        $eventTypes = isset($validated['event_types']) && is_array($validated['event_types'])
            ? array_values($validated['event_types'])
            : [];

        try {
            $payload = $this->dashboardService->trends(
                user: $user,
                filters: $criteria,
                granularity: $granularity,
                compare: $compare,
                eventTypes: $eventTypes,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($payload);
    }
}
