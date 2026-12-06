<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Ads\Concerns;

use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\Ads\AdMetricsAggregator;
use App\Domain\Ads\AdRequestContext;
use App\Domain\Tenancy\DataScopeResolver;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

trait HandlesAdControllerHelpers
{
    /**
     * @param  Builder<Model>  $query
     */
    protected function applyAccountRelationFilters(Builder $query, Request $request, string $relation = 'adAccount'): void
    {
        $platformId = $request->query('platform_id');
        $storeId = $request->query('store_id');
        $accountType = $request->query('account_type');
        $marketplace = $request->query('marketplace');
        $brand = $request->query('brand');
        $productLine = $request->query('product_line');
        $ownerUserId = $request->query('owner_user_id');

        $hasAny = (is_numeric($platformId) && (int) $platformId > 0)
            || (is_numeric($storeId) && (int) $storeId > 0)
            || (is_string($accountType) && trim($accountType) !== '')
            || (is_string($marketplace) && trim($marketplace) !== '')
            || (is_string($brand) && trim($brand) !== '')
            || (is_string($productLine) && trim($productLine) !== '')
            || (is_numeric($ownerUserId) && (int) $ownerUserId > 0);

        if (! $hasAny) {
            return;
        }

        $query->whereHas($relation, static function (Builder $sub) use (
            $platformId,
            $storeId,
            $accountType,
            $marketplace,
            $brand,
            $productLine,
            $ownerUserId,
        ): void {
            if (is_numeric($platformId) && (int) $platformId > 0) {
                $sub->where('platform_id', (int) $platformId);
            }
            if (is_numeric($storeId) && (int) $storeId > 0) {
                $sub->where('store_id', (int) $storeId);
            }
            if (is_string($accountType) && trim($accountType) !== '') {
                $sub->where('account_type', trim($accountType));
            }
            if (is_string($marketplace) && trim($marketplace) !== '') {
                $sub->where('marketplace', strtoupper(trim($marketplace)));
            }
            if (is_string($brand) && trim($brand) !== '') {
                $sub->where('brand', 'like', '%'.trim($brand).'%');
            }
            if (is_string($productLine) && trim($productLine) !== '') {
                $sub->where('product_line', 'like', '%'.trim($productLine).'%');
            }
            if (is_numeric($ownerUserId) && (int) $ownerUserId > 0) {
                $sub->where('owner_user_id', (int) $ownerUserId);
            }
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $sortableModelColumns
     * @param  class-string  $resourceClass
     */
    protected function paginateWithMetrics(
        Builder $query,
        Request $request,
        string $metricEntityType,
        string $tableName,
        array $sortableModelColumns,
        string $resourceClass,
        AdMetricsAggregator $metricsAggregator,
        AdRequestContext $requestContext,
    ): JsonResponse {
        $window = $requestContext->resolveAttributionWindow($request);
        $displayCurrency = $requestContext->resolveDisplayCurrency($request);
        $dateFrom = is_string($request->query('date_from')) ? $request->query('date_from') : null;
        $dateTo = is_string($request->query('date_to')) ? $request->query('date_to') : null;

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $page = max(1, (int) $request->integer('page', 1));
        $rawSortBy = is_string($request->query('sort_by')) ? trim((string) $request->query('sort_by')) : '';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'asc'
            ? 'asc'
            : 'desc';

        if ($rawSortBy !== '' && $metricsAggregator->isMetricSortField($rawSortBy)) {
            $candidates = (clone $query)->select(["{$tableName}.id", "{$tableName}.ad_account_id"])->get();

            /** @var array<int, int> $entityAccountMap */
            $entityAccountMap = [];
            foreach ($candidates as $candidate) {
                $entityAccountMap[(int) $candidate->getKey()] = (int) $candidate->getAttribute('ad_account_id');
            }

            $allIds = array_keys($entityAccountMap);
            $metricsById = $metricsAggregator->aggregateForEntities(
                entityType: $metricEntityType,
                entityIds: $allIds,
                dateFrom: $dateFrom,
                dateTo: $dateTo,
                window: $window,
                displayCurrency: $displayCurrency,
                entityAccountMap: $entityAccountMap,
            );

            $sortedIds = $metricsAggregator->sortEntityIdsByMetric($allIds, $metricsById, $rawSortBy, $sortDir);
            $total = count($sortedIds);
            $pageIds = array_slice($sortedIds, ($page - 1) * $perPage, $perPage);

            $modelsById = $pageIds === []
                ? collect()
                : (clone $query)->whereIn("{$tableName}.id", $pageIds)->get()->keyBy('id');

            $orderedModels = [];
            foreach ($pageIds as $id) {
                $model = $modelsById->get($id);
                if ($model instanceof Model) {
                    $model->setAttribute('computed_metrics', $metricsById[$id] ?? null);
                    $orderedModels[] = $model;
                }
            }

            $paginator = new LengthAwarePaginator($orderedModels, $total, $perPage, $page);

            return ApiResponse::success([
                'items' => $resourceClass::collection($paginator->items())->resolve($request),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
            ]);
        }

        $modelSortCol = in_array($rawSortBy, $sortableModelColumns, true) ? $rawSortBy : 'id';
        $modelSortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'desc'
            ? 'desc'
            : 'asc';

        $paginator = $query->orderBy("{$tableName}.{$modelSortCol}", $modelSortDir)->paginate($perPage);
        $items = $paginator->items();

        /** @var array<int, int> $entityAccountMap */
        $entityAccountMap = [];
        foreach ($items as $item) {
            if ($item instanceof Model) {
                $entityAccountMap[(int) $item->getKey()] = (int) $item->getAttribute('ad_account_id');
            }
        }

        $metricsById = $metricsAggregator->aggregateForEntities(
            entityType: $metricEntityType,
            entityIds: array_keys($entityAccountMap),
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            window: $window,
            displayCurrency: $displayCurrency,
            entityAccountMap: $entityAccountMap,
        );

        foreach ($items as $item) {
            if ($item instanceof Model) {
                $item->setAttribute('computed_metrics', $metricsById[(int) $item->getKey()] ?? null);
            }
        }

        return ApiResponse::success([
            'items' => $resourceClass::collection($items)->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    protected function attachMetricsToModel(
        Model $model,
        string $metricEntityType,
        Request $request,
        AdMetricsAggregator $metricsAggregator,
        AdRequestContext $requestContext,
    ): void {
        $window = $requestContext->resolveAttributionWindow($request);
        $displayCurrency = $requestContext->resolveDisplayCurrency($request);
        $dateFrom = is_string($request->query('date_from')) ? $request->query('date_from') : null;
        $dateTo = is_string($request->query('date_to')) ? $request->query('date_to') : null;

        $id = (int) $model->getKey();
        $accountId = (int) $model->getAttribute('ad_account_id');

        $metricsById = $metricsAggregator->aggregateForEntities(
            entityType: $metricEntityType,
            entityIds: [$id],
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            window: $window,
            displayCurrency: $displayCurrency,
            entityAccountMap: [$id => $accountId],
        );

        $model->setAttribute('computed_metrics', $metricsById[$id] ?? null);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @param  list<string>  $relations
     * @param  callable(User, TModel): bool  $scopeCheck
     * @param  list<string>  $withCount
     * @return TModel|JsonResponse
     */
    protected function findScopedModel(
        User $user,
        string $rawId,
        string $modelClass,
        array $relations,
        callable $scopeCheck,
        DataScopeResolver $dataScopeResolver,
        string $notFoundMessage,
        array $withCount = [],
    ): Model|JsonResponse {
        if (! ctype_digit($rawId) || (int) $rawId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, $notFoundMessage, 404);
        }

        $id = (int) $rawId;

        $record = $dataScopeResolver->withoutAdDataScope(static function () use ($modelClass, $relations, $withCount, $id): ?Model {
            $builder = $modelClass::query()->with($relations);
            if ($withCount !== []) {
                $builder->withCount($withCount);
            }

            return $builder->find($id);
        });

        if (! $record instanceof $modelClass) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, $notFoundMessage, 404);
        }

        if (! $scopeCheck($user, $record)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $resolvedResource
     */
    protected function respondFromMutationResult(
        array $mutationResult,
        array $resolvedResource,
        int $successStatus = 200,
    ): JsonResponse {
        if (($mutationResult['rate_limited'] ?? false) === true) {
            return ApiResponse::error(
                ApiResponse::CODE_RATE_LIMITED,
                (string) ($mutationResult['error_message'] ?? 'Ad platform rate limit exceeded'),
                429,
                $resolvedResource,
            );
        }

        return ApiResponse::success($resolvedResource, 'ok', $successStatus);
    }

    protected function conflictResponse(IdempotencyConflictException $e): JsonResponse
    {
        return ApiResponse::error(ApiResponse::CODE_CONFLICT, $e->getMessage(), 409);
    }

    protected function parseBoolQuery(mixed $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_numeric($raw)) {
            return (int) $raw === 1;
        }
        if (is_string($raw)) {
            $lower = strtolower(trim($raw));
            if (in_array($lower, ['true', '1', 'yes'], true)) {
                return true;
            }
            if (in_array($lower, ['false', '0', 'no'], true)) {
                return false;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildSyncOptions(Request $request, AdRequestContext $requestContext): array
    {
        $fault = $requestContext->resolveMockFault($request);

        return $fault !== null ? ['fault' => $fault] : [];
    }
}
