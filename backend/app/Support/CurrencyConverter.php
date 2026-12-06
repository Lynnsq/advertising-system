<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use RuntimeException;

class CurrencyConverter
{
    /**
     * In-request rate cache keyed by "{tenantOrGlobal}:{from}:{to}:{asOfDate}".
     *
     * @var array<string, string>
     */
    private array $rateCache = [];

    public function __construct(
        private readonly MetricsCalculator $metrics,
    ) {}

    public function clearCache(): void
    {
        $this->rateCache = [];
    }

    public function resolveRate(
        string $fromCurrency,
        string $toCurrency,
        ?int $tenantId = null,
        ?string $asOfDate = null,
    ): string {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === '' || $to === '') {
            throw new InvalidArgumentException('Both source and target currency codes must be provided.');
        }

        if ($from === $to) {
            return '1.0000';
        }

        $effectiveDate = $this->normalizeAsOfDate($asOfDate);
        $cacheKey = sprintf('%s:%s:%s:%s', $tenantId !== null ? (string) $tenantId : 'global', $from, $to, $effectiveDate);

        if (isset($this->rateCache[$cacheKey])) {
            return $this->rateCache[$cacheKey];
        }

        $rate = $this->lookupDirectRate($tenantId, $from, $to, $effectiveDate);

        if ($rate === null) {
            $inverseSourceRate = $this->lookupDirectRate($tenantId, $to, $from, $effectiveDate);
            if ($inverseSourceRate !== null && bccomp($inverseSourceRate, '0.0000', 4) > 0) {
                $rate = $this->metrics->divide('1', $inverseSourceRate, 4);
            }
        }

        if ($rate === null) {
            throw new RuntimeException(
                sprintf('Exchange rate not found for %s -> %s as of %s.', $from, $to, $effectiveDate),
            );
        }

        $this->rateCache[$cacheKey] = $rate;

        return $rate;
    }

    public function convert(
        int|float|string $amount,
        string $fromCurrency,
        string $toCurrency,
        ?int $tenantId = null,
        ?string $asOfDate = null,
        int $scale = 2,
    ): string {
        if ($scale < 0) {
            throw new InvalidArgumentException('Scale must be non-negative.');
        }

        $rawAmount = $this->metrics->parseRawDecimal($amount);
        $rate = $this->resolveRate($fromCurrency, $toCurrency, $tenantId, $asOfDate);

        $product = bcmul($rawAmount, $rate, $scale + 6);

        return $this->metrics->roundHalfUp($product, $scale);
    }

    private function lookupDirectRate(
        ?int $tenantId,
        string $fromCurrency,
        string $toCurrency,
        string $asOfDate,
    ): ?string {
        if ($tenantId !== null) {
            $tenantRate = ExchangeRate::query()
                ->where('tenant_id', $tenantId)
                ->where('from_currency', $fromCurrency)
                ->where('to_currency', $toCurrency)
                ->whereDate('effective_date', '<=', $asOfDate)
                ->orderByDesc('effective_date')
                ->orderByDesc('id')
                ->value('rate');

            if ($tenantRate !== null) {
                return $this->metrics->normalizeDecimal((string) $tenantRate, 4);
            }
        }

        $globalRate = ExchangeRate::query()
            ->whereNull('tenant_id')
            ->where('from_currency', $fromCurrency)
            ->where('to_currency', $toCurrency)
            ->whereDate('effective_date', '<=', $asOfDate)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->value('rate');

        if ($globalRate !== null) {
            return $this->metrics->normalizeDecimal((string) $globalRate, 4);
        }

        return null;
    }

    private function normalizeAsOfDate(?string $asOfDate): string
    {
        if ($asOfDate === null || trim($asOfDate) === '') {
            return Carbon::now('UTC')->format('Y-m-d');
        }

        return Carbon::parse(trim($asOfDate), 'UTC')->format('Y-m-d');
    }
}
