<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform;

use App\Support\MetricsCalculator;
use InvalidArgumentException;

class MultiplierCalculator
{
    /**
     * @var list<string>
     */
    public const array PLACEMENTS = [
        'search_ingrid',
        'buy_box',
        'item_page',
        'home_page',
        'search_carousel',
    ];

    /**
     * @var list<string>
     */
    public const array DEVICES = [
        'desktop',
        'mobile',
        'app',
    ];

    public function __construct(
        private readonly MetricsCalculator $metrics,
    ) {}

    /**
     * @param  array<string, int|float|string|null>  $placementMultipliers
     * @param  array<string, int|float|string|null>  $platformMultipliers
     * @return array{
     *     base_bid: string,
     *     max_effective_bid: string,
     *     increase_pct: string,
     *     multiplier_factor: string,
     *     exceeds_warning: bool,
     *     warn_threshold: string,
     *     max_placement: string,
     *     max_device: string,
     *     placement_multipliers: array<string, string>,
     *     platform_multipliers: array<string, string>,
     *     matrix: array<string, array<string, string>>,
     * }
     */
    public function calculate(
        int|float|string $baseBid,
        array $placementMultipliers = [],
        array $platformMultipliers = [],
        int|float|string|null $warnThreshold = null,
    ): array {
        $normalizedBaseBid = $this->metrics->normalizeDecimal($baseBid, 4);
        if (bccomp($normalizedBaseBid, '0.0000', 4) <= 0) {
            throw new InvalidArgumentException('Base bid must be greater than zero.');
        }

        $maxAllowedPct = $this->metrics->normalizeDecimal(
            (string) config('ad_platform.walmart_defaults.max_multiplier_pct', '900.0000'),
            4,
        );

        $normalizedPlacements = $this->normalizeMultiplierGroup(
            $placementMultipliers,
            self::PLACEMENTS,
            'placement',
            $maxAllowedPct,
        );

        $normalizedDevices = $this->normalizeMultiplierGroup(
            $platformMultipliers,
            self::DEVICES,
            'platform',
            $maxAllowedPct,
        );

        $maxPlacement = self::PLACEMENTS[0];
        $maxPlacementPct = $normalizedPlacements[$maxPlacement];
        foreach (self::PLACEMENTS as $placement) {
            if (bccomp($normalizedPlacements[$placement], $maxPlacementPct, 4) > 0) {
                $maxPlacement = $placement;
                $maxPlacementPct = $normalizedPlacements[$placement];
            }
        }

        $maxDevice = self::DEVICES[0];
        $maxPlatformPct = $normalizedDevices[$maxDevice];
        foreach (self::DEVICES as $device) {
            if (bccomp($normalizedDevices[$device], $maxPlatformPct, 4) > 0) {
                $maxDevice = $device;
                $maxPlatformPct = $normalizedDevices[$device];
            }
        }

        $matrix = [];
        foreach (self::PLACEMENTS as $placement) {
            $placementFactor = bcadd('1', bcdiv($normalizedPlacements[$placement], '100', 8), 8);
            $matrix[$placement] = [];

            foreach (self::DEVICES as $device) {
                $deviceFactor = bcadd('1', bcdiv($normalizedDevices[$device], '100', 8), 8);
                $combinedFactor = bcmul($placementFactor, $deviceFactor, 12);
                $rawEffectiveBid = bcmul($normalizedBaseBid, $combinedFactor, 16);
                $matrix[$placement][$device] = $this->metrics->roundHalfUp($rawEffectiveBid, 4);
            }
        }

        $maxEffectiveBid = $matrix[$maxPlacement][$maxDevice];
        $multiplierFactor = $this->metrics->divide($maxEffectiveBid, $normalizedBaseBid, 4);

        $rawRatio = bcdiv($maxEffectiveBid, $normalizedBaseBid, 10);
        $increasePct = $this->metrics->roundHalfUp(bcmul(bcsub($rawRatio, '1', 10), '100', 10), 2);

        $rawWarnThreshold = ($warnThreshold === null || (is_string($warnThreshold) && trim($warnThreshold) === ''))
            ? (string) config('ad_platform.default_max_effective_cpc_multiplier_warn', '2.5')
            : $warnThreshold;
        $normalizedWarnThreshold = $this->metrics->normalizeDecimal($rawWarnThreshold, 4);
        $exceedsWarning = bccomp($multiplierFactor, $normalizedWarnThreshold, 4) >= 0;

        return [
            'base_bid' => $normalizedBaseBid,
            'max_effective_bid' => $maxEffectiveBid,
            'increase_pct' => $increasePct,
            'multiplier_factor' => $multiplierFactor,
            'exceeds_warning' => $exceedsWarning,
            'warn_threshold' => $normalizedWarnThreshold,
            'max_placement' => $maxPlacement,
            'max_device' => $maxDevice,
            'placement_multipliers' => $normalizedPlacements,
            'platform_multipliers' => $normalizedDevices,
            'matrix' => $matrix,
        ];
    }

    /**
     * @param  array<string, mixed>  $rawGroup
     * @param  list<string>  $allowedKeys
     * @return array<string, string>
     */
    private function normalizeMultiplierGroup(
        array $rawGroup,
        array $allowedKeys,
        string $groupName,
        string $maxAllowedPct,
    ): array {
        foreach (array_keys($rawGroup) as $key) {
            if (! in_array((string) $key, $allowedKeys, true)) {
                throw new InvalidArgumentException("Unsupported {$groupName} multiplier key: {$key}.");
            }
        }

        $normalized = [];

        foreach ($allowedKeys as $key) {
            if (! array_key_exists($key, $rawGroup) || $rawGroup[$key] === null || $rawGroup[$key] === '') {
                $normalized[$key] = '0.0000';

                continue;
            }

            $value = $rawGroup[$key];
            if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
                throw new InvalidArgumentException("Invalid {$groupName} multiplier value for {$key}.");
            }

            $decimal = $this->metrics->normalizeDecimal($value, 4);

            if (bccomp($decimal, '0.0000', 4) < 0 || bccomp($decimal, $maxAllowedPct, 4) > 0) {
                throw new InvalidArgumentException(
                    sprintf('%s multiplier for %s must be between 0 and %s%%; got %s%%.', ucfirst($groupName), $key, $maxAllowedPct, $decimal),
                );
            }

            $normalized[$key] = $decimal;
        }

        return $normalized;
    }
}
