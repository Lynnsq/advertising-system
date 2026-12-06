<?php

declare(strict_types=1);

namespace App\Domain\Ads;

use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdRequestContext
{
    private const DEFAULT_MAX_DATE = '2026-12-06';

    /**
     * @var list<string>
     */
    private const SUPPORTED_WINDOWS = ['3d', '14d', '30d'];

    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function resolveDisplayCurrency(Request $request): string
    {
        $queryCurrency = $request->query('display_currency') ?? $request->input('display_currency');
        if (is_string($queryCurrency) && preg_match('/^[A-Za-z]{3}$/', trim($queryCurrency)) === 1) {
            return strtoupper(trim($queryCurrency));
        }

        $headerCurrency = $request->header('X-Display-Currency');
        if (is_string($headerCurrency) && preg_match('/^[A-Za-z]{3}$/', trim($headerCurrency)) === 1) {
            return strtoupper(trim($headerCurrency));
        }

        $tenantDefault = $this->tenantContext->tenant()?->default_currency;
        if (is_string($tenantDefault) && preg_match('/^[A-Za-z]{3}$/', trim($tenantDefault)) === 1) {
            return strtoupper(trim($tenantDefault));
        }

        return 'USD';
    }

    public function resolveAttributionWindow(Request $request): string
    {
        $raw = $request->query('attribution_window')
            ?? $request->input('attribution_window')
            ?? $request->query('window')
            ?? $request->input('window');

        if (is_string($raw)) {
            $normalized = strtolower(trim($raw));
            if (in_array($normalized, self::SUPPORTED_WINDOWS, true)) {
                return $normalized;
            }
        }

        return '14d';
    }

    public function resolveIdempotencyKey(Request $request, ?string $bodyKey = null): string
    {
        $candidate = $bodyKey
            ?? $request->input('idempotency_key')
            ?? $request->header('X-Idempotency-Key');

        if (is_string($candidate) && trim($candidate) !== '') {
            return trim($candidate);
        }

        return (string) Str::uuid();
    }

    public function resolveMockFault(Request $request): ?string
    {
        $fault = $request->header('X-Mock-Fault');
        if (is_string($fault) && trim($fault) !== '') {
            return strtolower(trim($fault));
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function resolveDateRange(
        ?string $dateFrom,
        ?string $dateTo,
        string $table = 'ad_daily_metrics',
        ?string $entityType = null,
    ): array {
        $from = is_string($dateFrom) && trim($dateFrom) !== ''
            ? CarbonImmutable::parse(trim($dateFrom), 'UTC')->format('Y-m-d')
            : null;
        $to = is_string($dateTo) && trim($dateTo) !== ''
            ? CarbonImmutable::parse(trim($dateTo), 'UTC')->format('Y-m-d')
            : null;

        if ($from !== null && $to !== null) {
            return $from <= $to ? [$from, $to] : [$to, $from];
        }

        if ($to !== null) {
            $computedFrom = CarbonImmutable::parse($to, 'UTC')->subDays(29)->format('Y-m-d');

            return [$computedFrom, $to];
        }

        $maxMetricDate = $this->resolveMaxAvailableDate($table, $entityType);

        if ($from !== null) {
            $resolvedTo = $maxMetricDate >= $from ? $maxMetricDate : $from;

            return [$from, $resolvedTo];
        }

        $computedFrom = CarbonImmutable::parse($maxMetricDate, 'UTC')->subDays(29)->format('Y-m-d');

        return [$computedFrom, $maxMetricDate];
    }

    private function resolveMaxAvailableDate(string $table, ?string $entityType): string
    {
        $query = DB::table($table);

        $tenantId = $this->tenantContext->tenantId();
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        if ($table === 'ad_daily_metrics' && $entityType !== null && $entityType !== '') {
            $query->where('entity_type', $entityType);
        }

        $maxDate = $query->max('metric_date');

        if (is_string($maxDate) && trim($maxDate) !== '') {
            return CarbonImmutable::parse(trim($maxDate), 'UTC')->format('Y-m-d');
        }

        return self::DEFAULT_MAX_DATE;
    }
}
