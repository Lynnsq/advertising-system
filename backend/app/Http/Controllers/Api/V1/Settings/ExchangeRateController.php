<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpsertExchangeRateRequest;
use App\Http\Resources\Settings\ExchangeRateResource;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ExchangeRateController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = ExchangeRate::forTenant($this->tenantContext->tenantId());

        $fromCurrency = $request->query('from_currency');
        if (is_string($fromCurrency) && trim($fromCurrency) !== '') {
            $query->where('from_currency', strtoupper(trim($fromCurrency)));
        }

        $toCurrency = $request->query('to_currency');
        if (is_string($toCurrency) && trim($toCurrency) !== '') {
            $query->where('to_currency', strtoupper(trim($toCurrency)));
        }

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.strtoupper(trim($keyword)).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('from_currency', 'like', $term)
                    ->orWhere('to_currency', 'like', $term);
            });
        }

        $effectiveDate = $request->query('effective_date');
        if (is_string($effectiveDate) && trim($effectiveDate) !== '') {
            $query->whereDate('effective_date', trim($effectiveDate));
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query
            ->orderByDesc('effective_date')
            ->orderBy('from_currency')
            ->orderBy('to_currency')
            ->orderByRaw('tenant_id IS NULL ASC')
            ->orderBy('id')
            ->paginate($perPage);

        return ApiResponse::success([
            'items' => ExchangeRateResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function upsert(UpsertExchangeRateRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $wantsGlobal = $request->boolean('is_global') || ! $this->tenantContext->hasTenant();

        if ($wantsGlobal && ! $user->is_platform_admin) {
            return ApiResponse::error(
                ApiResponse::CODE_FORBIDDEN,
                'Only platform administrators can manage global exchange rates',
                403,
            );
        }

        $targetTenantId = $wantsGlobal ? null : $this->tenantContext->tenantId();
        $fromCurrency = (string) $validated['from_currency'];
        $toCurrency = (string) $validated['to_currency'];
        $effectiveDate = Carbon::parse((string) $validated['effective_date'])->format('Y-m-d');
        $normalizedRate = bcadd((string) $validated['rate'], '0', 4);

        $lookup = ExchangeRate::query()
            ->where('from_currency', $fromCurrency)
            ->where('to_currency', $toCurrency)
            ->whereDate('effective_date', $effectiveDate);

        if ($targetTenantId === null) {
            $lookup->whereNull('tenant_id');
        } else {
            $lookup->where('tenant_id', $targetTenantId);
        }

        /** @var ExchangeRate|null $existing */
        $existing = $lookup->first();

        if ($existing instanceof ExchangeRate) {
            $before = $existing->toArray();
            $existing->update(['rate' => $normalizedRate]);
            $record = $existing->fresh() ?? $existing;
            $action = 'update_exchange_rate';
        } else {
            $before = null;
            $record = ExchangeRate::query()->create([
                'tenant_id' => $targetTenantId,
                'from_currency' => $fromCurrency,
                'to_currency' => $toCurrency,
                'rate' => $normalizedRate,
                'effective_date' => $effectiveDate,
            ]);
            $action = 'create_exchange_rate';
        }

        $logCallback = function () use ($action, $record, $before, $targetTenantId): void {
            $this->auditLogger->log(
                module: 'settings',
                action: $action,
                auditableType: ExchangeRate::class,
                auditableId: $record->id,
                before: $before,
                after: $record->toArray(),
                tenantId: $targetTenantId,
            );
        };

        if ($targetTenantId === null) {
            $this->tenantContext->runWithoutTenantScope($logCallback);
        } else {
            $logCallback();
        }

        return ApiResponse::success((new ExchangeRateResource($record))->resolve());
    }

    public function destroy(Request $request, string $exchangeRate): JsonResponse
    {
        if (! ctype_digit($exchangeRate) || (int) $exchangeRate <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Exchange rate not found', 404);
        }

        $record = ExchangeRate::query()->find((int) $exchangeRate);

        if (! $record instanceof ExchangeRate) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Exchange rate not found', 404);
        }

        /** @var User $user */
        $user = $request->user();

        if ($record->tenant_id === null) {
            if (! $user->is_platform_admin) {
                return ApiResponse::error(
                    ApiResponse::CODE_FORBIDDEN,
                    'Only platform administrators can delete global exchange rates',
                    403,
                );
            }
        } elseif ($this->tenantContext->hasTenant() && (int) $record->tenant_id !== (int) $this->tenantContext->tenantId()) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Exchange rate not found', 404);
        } elseif (! $this->tenantContext->hasTenant() && ! $user->is_platform_admin) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient scope to delete exchange rate', 403);
        }

        $before = $record->toArray();
        $recordId = $record->id;
        $recordTenantId = $record->tenant_id;

        $record->delete();

        $logCallback = function () use ($recordId, $before, $recordTenantId): void {
            $this->auditLogger->log(
                module: 'settings',
                action: 'delete_exchange_rate',
                auditableType: ExchangeRate::class,
                auditableId: $recordId,
                before: $before,
                tenantId: $recordTenantId,
            );
        };

        if ($recordTenantId === null) {
            $this->tenantContext->runWithoutTenantScope($logCallback);
        } else {
            $logCallback();
        }

        return ApiResponse::success(null, 'ok');
    }
}
