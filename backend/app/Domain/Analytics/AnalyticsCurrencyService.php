<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use RuntimeException;

class AnalyticsCurrencyService
{
    public function __construct(
        private readonly CurrencyConverter $currencyConverter,
        private readonly MetricsCalculator $metricsCalculator,
    ) {}

    public function convertAmount(
        int|float|string|null $amount,
        string $fromCurrency,
        string $toCurrency,
        ?int $tenantId,
        string $asOfDate,
        int $scale = 6,
    ): string {
        $rawAmount = $this->metricsCalculator->parseRawDecimal($amount);

        if (bccomp($rawAmount, '0', max($scale, 8)) === 0) {
            return $this->metricsCalculator->roundHalfUp('0', $scale);
        }

        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === '' || $to === '') {
            return $this->metricsCalculator->normalizeDecimal($rawAmount, $scale);
        }

        if ($from === $to) {
            return $this->metricsCalculator->normalizeDecimal($rawAmount, $scale);
        }

        foreach ([$asOfDate, null, '2099-12-31'] as $candidateDate) {
            try {
                return $this->currencyConverter->convert($rawAmount, $from, $to, $tenantId, $candidateDate, $scale);
            } catch (RuntimeException) {
                // Fall back to latest available rate or USD pivot.
            }
        }

        if ($from !== 'USD' && $to !== 'USD') {
            $usdAmount = $this->convertAmount($rawAmount, $from, 'USD', $tenantId, $asOfDate, $scale + 4);

            return $this->convertAmount($usdAmount, 'USD', $to, $tenantId, $asOfDate, $scale);
        }

        throw new RuntimeException(sprintf('Exchange rate not found for %s -> %s.', $from, $to));
    }

    public function roundMonetary(string $amount, int $scale = 2): string
    {
        return $this->metricsCalculator->roundHalfUp($amount, $scale);
    }
}
