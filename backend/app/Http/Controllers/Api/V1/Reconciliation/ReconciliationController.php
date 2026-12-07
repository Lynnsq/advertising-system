<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reconciliation;

use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\Ads\AdRequestContext;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Reconciliation\ReconciliationService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reconciliation\RunReconciliationRequest;
use App\Http\Resources\Reconciliation\ReconciliationLogResource;
use App\Models\ReconciliationLog;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReconciliationController extends Controller
{
    public function __construct(
        private readonly ReconciliationService $reconciliationService,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly AdRequestContext $requestContext,
    ) {}

    public function run(RunReconciliationRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $params = $request->validated();

        $headerIdem = $request->header('X-Idempotency-Key');
        if (is_string($headerIdem) && trim($headerIdem) !== '') {
            $params['idempotency_key'] = trim($headerIdem);
        }

        $fault = $this->requestContext->resolveMockFault($request);
        if ($fault !== null) {
            $params['fault'] = $fault;
        }

        try {
            $result = $this->reconciliationService->run($user, $params);
        } catch (PlatformRateLimitException $e) {
            return ApiResponse::error(ApiResponse::CODE_RATE_LIMITED, $e->getMessage(), 429);
        } catch (PlatformSyncException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        return ApiResponse::success($result['data'], 'ok', $result['http_status']);
    }

    public function logs(Request $request): JsonResponse
    {
        $query = ReconciliationLog::query()
            ->with('adAccount');

        $adAccountId = $request->query('ad_account_id');
        if (is_numeric($adAccountId) && (int) $adAccountId > 0) {
            $query->where('ad_account_id', (int) $adAccountId);
        }

        $syncMode = $request->query('sync_mode');
        if (is_string($syncMode) && trim($syncMode) !== '') {
            $query->where('sync_mode', strtolower(trim($syncMode)));
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', strtolower(trim($status)));
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => ReconciliationLogResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, string $reconciliationLog): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! ctype_digit($reconciliationLog) || (int) $reconciliationLog <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Reconciliation log not found', 404);
        }

        $id = (int) $reconciliationLog;

        $log = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?ReconciliationLog => ReconciliationLog::query()
                ->with('adAccount')
                ->find($id),
        );

        if (! $log instanceof ReconciliationLog) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Reconciliation log not found', 404);
        }

        if (! $this->scopeGuard->allowsReconciliationLog($user, $log)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return ApiResponse::success((new ReconciliationLogResource($log))->resolve($request));
    }
}
