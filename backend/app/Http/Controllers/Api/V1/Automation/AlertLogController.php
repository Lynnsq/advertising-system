<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Automation;

use App\Domain\Ads\AdScopeGuard;
use App\Domain\Tenancy\DataScopeResolver;
use App\Http\Controllers\Controller;
use App\Http\Resources\Alerts\AlertLogResource;
use App\Models\AlertLog;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AlertLogController extends Controller
{
    /**
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = [
        'id',
        'metric_type',
        'severity',
        'delivery_status',
        'delivery_mode',
        'circuit_breaker_applied',
        'triggered_at',
        'sent_at',
        'created_at',
    ];

    public function __construct(
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AlertLog::query()
            ->with(['rule', 'adAccount', 'campaign']);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('title', 'like', $term)
                    ->orWhere('message', 'like', $term);
            });
        }

        foreach (['alert_rule_id', 'ad_account_id', 'campaign_id'] as $intFilter) {
            $value = $request->query($intFilter);
            if (is_numeric($value) && (int) $value > 0) {
                $query->where($intFilter, (int) $value);
            }
        }

        foreach (['metric_type', 'severity', 'delivery_status', 'delivery_mode'] as $stringFilter) {
            $value = $request->query($stringFilter);
            if (is_string($value) && trim($value) !== '') {
                $query->where($stringFilter, trim($value));
            }
        }

        $circuitBreaker = $this->parseBoolQuery($request->query('circuit_breaker_applied'));
        if ($circuitBreaker !== null) {
            $query->where('circuit_breaker_applied', $circuitBreaker);
        }

        $dateFrom = $request->query('date_from');
        if (is_string($dateFrom) && trim($dateFrom) !== '') {
            $trimmedFrom = trim($dateFrom);
            $parsedFrom = Carbon::parse($trimmedFrom, 'UTC');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedFrom) === 1) {
                $parsedFrom = $parsedFrom->startOfDay();
            }
            $query->where('triggered_at', '>=', $parsedFrom->utc());
        }

        $dateTo = $request->query('date_to');
        if (is_string($dateTo) && trim($dateTo) !== '') {
            $trimmedTo = trim($dateTo);
            $parsedTo = Carbon::parse($trimmedTo, 'UTC');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedTo) === 1) {
                $parsedTo = $parsedTo->endOfDay();
            }
            $query->where('triggered_at', '<=', $parsedTo->utc());
        }

        $rawSortBy = is_string($request->query('sort_by')) ? trim((string) $request->query('sort_by')) : '';
        $sortBy = in_array($rawSortBy, self::SORTABLE_COLUMNS, true) ? $rawSortBy : 'id';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'asc'
            ? 'asc'
            : 'desc';

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);

        return ApiResponse::success([
            'items' => AlertLogResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, string $alertLog): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! ctype_digit($alertLog) || (int) $alertLog <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Alert log not found', 404);
        }

        $id = (int) $alertLog;

        $record = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AlertLog => AlertLog::query()
                ->with(['rule', 'adAccount', 'campaign'])
                ->find($id),
        );

        if (! $record instanceof AlertLog) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Alert log not found', 404);
        }

        if (! $this->scopeGuard->allowsAlertLog($user, $record)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return ApiResponse::success((new AlertLogResource($record))->resolve($request));
    }

    private function parseBoolQuery(mixed $raw): ?bool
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
}
