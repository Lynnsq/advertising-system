<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform;

use App\Models\SystemDictionary;
use App\Support\MetricsCalculator;
use InvalidArgumentException;

class WalmartRuleValidator
{
    public function __construct(
        private readonly MetricsCalculator $metrics,
    ) {}

    /**
     * @return array<string, string>
     */
    public function resolveThresholds(?int $tenantId = null): array
    {
        /** @var array<string, mixed> $defaults */
        $defaults = (array) config('ad_platform.walmart_defaults', []);
        $thresholds = [];

        foreach ($defaults as $key => $value) {
            $thresholds[(string) $key] = (string) $value;
        }

        $query = SystemDictionary::query()
            ->where('group_code', 'walmart_thresholds')
            ->where('is_active', true);

        if ($tenantId !== null) {
            $query->where(static function ($sub) use ($tenantId): void {
                $sub->whereNull('tenant_id')
                    ->orWhere('tenant_id', $tenantId);
            });
        } else {
            $query->whereNull('tenant_id');
        }

        // Apply global overrides first, then tenant-specific overrides so tenant always wins.
        $records = $query
            ->orderByRaw('tenant_id IS NOT NULL ASC')
            ->orderBy('id')
            ->get();

        foreach ($records as $record) {
            $extracted = $this->extractDictionaryThresholdValue($record);
            if ($extracted !== null) {
                $thresholds[$record->item_key] = $extracted;
            }
        }

        return $thresholds;
    }

    /**
     * @return list<string>
     */
    public function validateCampaignBudgets(
        string $campaignType,
        int|float|string $dailyBudget,
        int|float|string|null $totalBudget,
        ?int $tenantId = null,
    ): array {
        $errors = [];
        $normalizedType = $this->normalizeCampaignType($campaignType);
        $thresholds = $this->resolveThresholds($tenantId);

        [$minDailyRaw, $minTotalRaw] = match ($normalizedType) {
            'sponsored_products' => [
                $thresholds['sp_min_daily_budget'] ?? '10.00',
                $thresholds['sp_min_total_budget'] ?? '50.00',
            ],
            'sponsored_brands' => [
                $thresholds['sb_min_daily_budget'] ?? '50.00',
                $thresholds['sb_min_total_budget'] ?? '100.00',
            ],
            'sponsored_videos' => [
                $thresholds['sv_min_daily_budget'] ?? $thresholds['sb_min_daily_budget'] ?? '50.00',
                $thresholds['sv_min_total_budget'] ?? $thresholds['sb_min_total_budget'] ?? '100.00',
            ],
            'dss' => [
                $thresholds['dss_min_daily_budget'] ?? '25.00',
                $thresholds['dss_min_total_budget'] ?? '50.00',
            ],
            default => [null, null],
        };

        if ($minDailyRaw === null || $minTotalRaw === null) {
            return ["Unsupported campaign type: {$campaignType}."];
        }

        $minDaily = $this->metrics->normalizeDecimal($minDailyRaw, 2);
        $minTotal = $this->metrics->normalizeDecimal($minTotalRaw, 2);

        $dailyNorm = $this->tryNormalizeDecimal($dailyBudget, 2);
        if ($dailyNorm === null) {
            $errors[] = 'Daily budget must be a valid decimal number.';
        } elseif (bccomp($dailyNorm, $minDaily, 2) < 0) {
            $errors[] = sprintf(
                'Daily budget ($%s) must be at least $%s for %s.',
                $dailyNorm,
                $minDaily,
                $normalizedType,
            );
        }

        if ($totalBudget !== null && (! is_string($totalBudget) || trim($totalBudget) !== '')) {
            $totalNorm = $this->tryNormalizeDecimal($totalBudget, 2);
            if ($totalNorm === null) {
                $errors[] = 'Total budget must be a valid decimal number.';
            } else {
                if (bccomp($totalNorm, $minTotal, 2) < 0) {
                    $errors[] = sprintf(
                        'Total budget ($%s) must be at least $%s for %s.',
                        $totalNorm,
                        $minTotal,
                        $normalizedType,
                    );
                }

                if ($dailyNorm !== null && bccomp($totalNorm, $dailyNorm, 2) < 0) {
                    $errors[] = sprintf(
                        'Total budget ($%s) must be greater than or equal to daily budget ($%s).',
                        $totalNorm,
                        $dailyNorm,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    public function validateBid(
        string $campaignType,
        string $targetingType,
        int|float|string $bid,
        ?int $tenantId = null,
    ): array {
        $errors = [];
        $normalizedType = $this->normalizeCampaignType($campaignType);
        $normalizedTargeting = strtolower(trim($targetingType));
        $thresholds = $this->resolveThresholds($tenantId);

        $minBidRaw = match ($normalizedType) {
            'sponsored_products' => match ($normalizedTargeting) {
                'auto' => $thresholds['sp_auto_min_bid'] ?? '0.2000',
                'manual' => $thresholds['sp_manual_min_bid'] ?? '0.3000',
                default => null,
            },
            'sponsored_brands' => $thresholds['sb_min_bid'] ?? '0.5000',
            'sponsored_videos' => $thresholds['sv_min_bid'] ?? '0.5000',
            'dss' => $thresholds['dss_min_cpm_bid'] ?? '2.0000',
            default => null,
        };

        if ($minBidRaw === null) {
            if (! in_array($normalizedType, ['sponsored_products', 'sponsored_brands', 'sponsored_videos', 'dss'], true)) {
                return ["Unsupported campaign type: {$campaignType}."];
            }

            return ["Unsupported targeting type '{$targetingType}' for {$normalizedType}."];
        }

        $minBid = $this->metrics->normalizeDecimal($minBidRaw, 4);
        $bidNorm = $this->tryNormalizeDecimal($bid, 4);

        if ($bidNorm === null) {
            $errors[] = 'Bid must be a valid decimal number.';
        } elseif (bccomp($bidNorm, $minBid, 4) < 0) {
            $errors[] = sprintf(
                'Bid ($%s) must be at least $%s for %s (%s).',
                $bidNorm,
                $minBid,
                $normalizedType,
                $normalizedTargeting !== '' ? $normalizedTargeting : 'default',
            );
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    public function validateDssLineItem(
        int|float|string $cpmBid,
        int|float|string $budget,
        ?int $tenantId = null,
    ): array {
        $errors = [];
        $thresholds = $this->resolveThresholds($tenantId);

        $minCpmBid = $this->metrics->normalizeDecimal($thresholds['dss_min_cpm_bid'] ?? '2.0000', 4);
        $minBudget = $this->metrics->normalizeDecimal($thresholds['dss_min_line_item_budget'] ?? '50.00', 2);

        $cpmBidNorm = $this->tryNormalizeDecimal($cpmBid, 4);
        if ($cpmBidNorm === null) {
            $errors[] = 'CPM bid must be a valid decimal number.';
        } elseif (bccomp($cpmBidNorm, $minCpmBid, 4) < 0) {
            $errors[] = sprintf(
                'CPM bid ($%s) must be at least $%s for DSS line item.',
                $cpmBidNorm,
                $minCpmBid,
            );
        }

        $budgetNorm = $this->tryNormalizeDecimal($budget, 2);
        if ($budgetNorm === null) {
            $errors[] = 'Line item budget must be a valid decimal number.';
        } elseif (bccomp($budgetNorm, $minBudget, 2) < 0) {
            $errors[] = sprintf(
                'Line item budget ($%s) must be at least $%s for DSS line item.',
                $budgetNorm,
                $minBudget,
            );
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $placementMultipliers
     * @param  array<string, mixed>  $platformMultipliers
     * @return list<string>
     */
    public function validateMultipliers(
        array $placementMultipliers,
        array $platformMultipliers,
        ?int $tenantId = null,
    ): array {
        $thresholds = $this->resolveThresholds($tenantId);
        $maxMultiplierPct = $this->metrics->normalizeDecimal(
            $thresholds['max_multiplier_pct'] ?? '900.0000',
            4,
        );

        $errors = [];

        $this->validateMultiplierGroup(
            group: $placementMultipliers,
            allowedKeys: MultiplierCalculator::PLACEMENTS,
            groupLabel: 'Placement',
            maxMultiplierPct: $maxMultiplierPct,
            errors: $errors,
        );

        $this->validateMultiplierGroup(
            group: $platformMultipliers,
            allowedKeys: MultiplierCalculator::DEVICES,
            groupLabel: 'Platform',
            maxMultiplierPct: $maxMultiplierPct,
            errors: $errors,
        );

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  list<string>  $allowedKeys
     * @param  list<string>  $errors
     */
    private function validateMultiplierGroup(
        array $group,
        array $allowedKeys,
        string $groupLabel,
        string $maxMultiplierPct,
        array &$errors,
    ): void {
        foreach ($group as $key => $value) {
            $keyStr = (string) $key;
            if (! in_array($keyStr, $allowedKeys, true)) {
                $errors[] = sprintf('%s multiplier key "%s" is not supported.', $groupLabel, $keyStr);

                continue;
            }

            if ($value === null || $value === '') {
                continue;
            }

            if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
                $errors[] = sprintf('%s multiplier "%s" must be numeric.', $groupLabel, $keyStr);

                continue;
            }

            $normalized = $this->tryNormalizeDecimal($value, 4);
            if ($normalized === null) {
                $errors[] = sprintf('%s multiplier "%s" must be a valid decimal percentage.', $groupLabel, $keyStr);

                continue;
            }

            if (bccomp($normalized, '0.0000', 4) < 0 || bccomp($normalized, $maxMultiplierPct, 4) > 0) {
                $errors[] = sprintf(
                    '%s multiplier "%s" (%s%%) must be between 0%% and %s%%.',
                    $groupLabel,
                    $keyStr,
                    $normalized,
                    $maxMultiplierPct,
                );
            }
        }
    }

    private function extractDictionaryThresholdValue(SystemDictionary $record): ?string
    {
        $extra = $record->extra;
        if (is_array($extra)) {
            foreach (['value', 'threshold', 'amount'] as $candidateKey) {
                if (isset($extra[$candidateKey]) && (is_int($extra[$candidateKey]) || is_float($extra[$candidateKey]) || is_string($extra[$candidateKey]))) {
                    $normalized = $this->tryNormalizeDecimal($extra[$candidateKey], 4);
                    if ($normalized !== null) {
                        return $normalized;
                    }
                }
            }
        }

        if (is_numeric($record->label_en)) {
            return $this->tryNormalizeDecimal($record->label_en, 4);
        }

        return null;
    }

    private function normalizeCampaignType(string $campaignType): string
    {
        return match (strtolower(trim($campaignType))) {
            'sp', 'sponsored_products' => 'sponsored_products',
            'sb', 'sponsored_brands' => 'sponsored_brands',
            'sv', 'sponsored_videos' => 'sponsored_videos',
            'dss' => 'dss',
            default => strtolower(trim($campaignType)),
        };
    }

    private function tryNormalizeDecimal(int|float|string $value, int $scale): ?string
    {
        try {
            return $this->metrics->normalizeDecimal($value, $scale);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
