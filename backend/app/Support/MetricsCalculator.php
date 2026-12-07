<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

class MetricsCalculator
{
    /**
     * @var list<string>
     */
    private const array SUPPORTED_WINDOWS = ['3d', '14d', '30d'];

    public function normalizeDecimal(int|float|string|null $value, int $scale = 4): string
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('Scale must be non-negative.');
        }

        $canonical = $this->parseDecimalString($value);

        return $this->roundHalfUp($canonical, $scale);
    }

    public function roundHalfUp(int|float|string $value, int $scale): string
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('Scale must be non-negative.');
        }

        $canonical = $this->parseDecimalString($value);
        $negative = str_starts_with($canonical, '-');
        $unsigned = $negative ? substr($canonical, 1) : $canonical;

        [$intPart, $fracPart] = array_pad(explode('.', $unsigned, 2), 2, '');

        if ($scale === 0) {
            $nextDigit = $fracPart[0] ?? '0';
            $roundedUnsigned = $intPart;

            if ($nextDigit >= '5') {
                $roundedUnsigned = bcadd($roundedUnsigned, '1', 0);
            }
        } else {
            $paddedFrac = str_pad($fracPart, $scale + 1, '0');
            $keptFrac = substr($paddedFrac, 0, $scale);
            $nextDigit = $paddedFrac[$scale];
            $roundedUnsigned = $intPart.'.'.$keptFrac;

            if ($nextDigit >= '5') {
                $ulp = '0.'.str_repeat('0', $scale - 1).'1';
                $roundedUnsigned = bcadd($roundedUnsigned, $ulp, $scale);
            }
        }

        if (bccomp($roundedUnsigned, '0', $scale) === 0) {
            return $roundedUnsigned;
        }

        return $negative ? '-'.$roundedUnsigned : $roundedUnsigned;
    }

    public function divide(int|float|string $numerator, int|float|string $denominator, int $scale = 4): string
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('Scale must be non-negative.');
        }

        $cleanNumerator = $this->parseDecimalString($numerator);
        $cleanDenominator = $this->parseDecimalString($denominator);

        $denominatorFracLength = str_contains($cleanDenominator, '.')
            ? strlen(explode('.', $cleanDenominator, 2)[1])
            : 0;

        $compareScale = max($scale, $denominatorFracLength, 8);
        if (bccomp($cleanDenominator, '0', $compareScale) <= 0) {
            return $this->roundHalfUp('0', $scale);
        }

        $workScale = $scale + 8;
        $quotient = bcdiv($cleanNumerator, $cleanDenominator, $workScale);

        return $this->roundHalfUp($quotient, $scale);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{
     *     impressions: int,
     *     clicks: int,
     *     orders: int,
     *     units: int,
     *     spend: string,
     *     advertised_sales: string,
     *     other_sales: string,
     *     sales: string,
     *     roas: string,
     *     acos: string,
     *     tacos: string,
     *     ctr: string,
     *     cpc: string,
     *     cpm: string,
     *     cvr: string,
     * }
     */
    public function computeWindowMetrics(
        array $raw,
        string $window = '14d',
        int|float|string|null $storeTotalSales = null,
    ): array {
        if (! in_array($window, self::SUPPORTED_WINDOWS, true)) {
            throw new InvalidArgumentException("Unsupported attribution window: {$window}. Expected 3d, 14d, or 30d.");
        }

        $impressions = (int) ($raw['impressions'] ?? 0);
        $clicks = (int) ($raw['clicks'] ?? 0);
        $orders = (int) ($raw["orders_{$window}"] ?? $raw['orders'] ?? 0);
        $units = (int) ($raw["units_{$window}"] ?? $raw['units'] ?? 0);

        $spend = $this->normalizeDecimal($this->scalarOrNull($raw['spend'] ?? null), 2);

        $hasBreakdownKeys = array_key_exists("advertised_sales_{$window}", $raw)
            || array_key_exists('advertised_sales', $raw)
            || array_key_exists("other_sales_{$window}", $raw)
            || array_key_exists('other_sales', $raw);

        if ($hasBreakdownKeys) {
            $advertisedSales = $this->normalizeDecimal(
                $this->scalarOrNull($raw["advertised_sales_{$window}"] ?? $raw['advertised_sales'] ?? null),
                2,
            );
            $otherSales = $this->normalizeDecimal(
                $this->scalarOrNull($raw["other_sales_{$window}"] ?? $raw['other_sales'] ?? null),
                2,
            );
        } elseif (array_key_exists("sales_{$window}", $raw) || array_key_exists('sales', $raw)) {
            $advertisedSales = $this->normalizeDecimal(
                $this->scalarOrNull($raw["sales_{$window}"] ?? $raw['sales'] ?? null),
                2,
            );
            $otherSales = '0.00';
        } else {
            $advertisedSales = '0.00';
            $otherSales = '0.00';
        }

        $sales = bcadd($advertisedSales, $otherSales, 2);

        $roas = $this->divide($sales, $spend, 4);
        $acos = $this->divide(bcmul($spend, '100', 2), $sales, 2);

        if ($storeTotalSales === null || (is_string($storeTotalSales) && trim($storeTotalSales) === '')) {
            $tacos = '0.00';
        } else {
            $normalizedStoreTotalSales = $this->normalizeDecimal($storeTotalSales, 2);
            $tacos = bccomp($normalizedStoreTotalSales, '0.00', 2) > 0
                ? $this->divide(bcmul($spend, '100', 2), $normalizedStoreTotalSales, 2)
                : '0.00';
        }

        $ctr = $this->divide(bcmul((string) $clicks, '100', 0), (string) $impressions, 2);
        $cpc = $this->divide($spend, (string) $clicks, 4);
        $cpm = $this->divide(bcmul($spend, '1000', 2), (string) $impressions, 4);
        $cvr = $this->divide(bcmul((string) $orders, '100', 0), (string) $clicks, 2);

        return [
            'impressions' => $impressions,
            'clicks' => $clicks,
            'orders' => $orders,
            'units' => $units,
            'spend' => $spend,
            'advertised_sales' => $advertisedSales,
            'other_sales' => $otherSales,
            'sales' => $sales,
            'roas' => $roas,
            'acos' => $acos,
            'tacos' => $tacos,
            'ctr' => $ctr,
            'cpc' => $cpc,
            'cpm' => $cpm,
            'cvr' => $cvr,
        ];
    }

    public function parseRawDecimal(int|float|string|null $value): string
    {
        return $this->parseDecimalString($value);
    }

    private function scalarOrNull(mixed $value): int|float|string|null
    {
        if (is_int($value) || is_float($value) || is_string($value) || $value === null) {
            return $value;
        }

        throw new InvalidArgumentException('Metric value must be scalar or null.');
    }

    private function parseDecimalString(int|float|string|null $value): string
    {
        if ($value === null) {
            return '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                throw new InvalidArgumentException('Non-finite float value cannot be normalized to decimal.');
            }

            $raw = (string) $value;
            if (! str_contains($raw, 'e') && ! str_contains($raw, 'E')) {
                return $raw === '-0' ? '0' : $raw;
            }
        } else {
            $raw = trim($value);
        }

        if ($raw === '') {
            return '0';
        }

        if (preg_match('/^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $raw) === 1) {
            $raw = str_replace(',', '', $raw);
        }

        if (preg_match('/^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))[eE]([+-]?\d+)$/', $raw, $sciMatches) === 1) {
            $sign = $sciMatches[1] === '-' ? '-' : '';
            $intDigits = $sciMatches[2];
            $fracDigits = $sciMatches[3] !== '' ? $sciMatches[3] : ($sciMatches[4] ?? '');
            $exponent = (int) $sciMatches[5];

            $digits = $intDigits.$fracDigits;
            $decimalPos = strlen($intDigits) + $exponent;

            if ($decimalPos <= 0) {
                $expanded = '0.'.str_repeat('0', -$decimalPos).$digits;
            } elseif ($decimalPos >= strlen($digits)) {
                $expanded = $digits.str_repeat('0', $decimalPos - strlen($digits));
            } else {
                $expanded = substr($digits, 0, $decimalPos).'.'.substr($digits, $decimalPos);
            }

            return $this->canonicalizeStandardDecimal($sign.$expanded);
        }

        if (preg_match('/^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))$/', $raw) !== 1) {
            throw new InvalidArgumentException("Invalid decimal string: {$raw}");
        }

        return $this->canonicalizeStandardDecimal($raw);
    }

    private function canonicalizeStandardDecimal(string $raw): string
    {
        $sign = '';
        if (str_starts_with($raw, '-')) {
            $sign = '-';
            $raw = substr($raw, 1);
        } elseif (str_starts_with($raw, '+')) {
            $raw = substr($raw, 1);
        }

        [$intDigits, $fracDigits] = array_pad(explode('.', $raw, 2), 2, '');
        $intPart = ltrim($intDigits, '0');
        if ($intPart === '') {
            $intPart = '0';
        }

        if ($intPart === '0' && ($fracDigits === '' || ltrim($fracDigits, '0') === '')) {
            return $fracDigits === '' ? '0' : '0.'.$fracDigits;
        }

        return $sign.$intPart.($fracDigits !== '' ? '.'.$fracDigits : '');
    }
}
