<?php

declare(strict_types=1);

$rawRetryBackoff = env('AD_PLATFORM_RETRY_BACKOFF_MS');

$retryBackoffMs = [200, 600, 1800];
if (is_string($rawRetryBackoff) && trim($rawRetryBackoff) !== '') {
    $parsedBackoff = array_values(array_map(
        static fn (string $ms): int => max(0, (int) trim($ms)),
        array_filter(
            explode(',', $rawRetryBackoff),
            static fn (string $ms): bool => trim($ms) !== '',
        ),
    ));

    if ($parsedBackoff !== []) {
        $retryBackoffMs = $parsedBackoff;
    }
}

return [
    'rate_limit' => [
        'max_requests_per_second' => max(1, (int) env('AD_PLATFORM_RATE_LIMIT_RPS', 10)),
        'window_ms' => max(1, (int) env('AD_PLATFORM_RATE_LIMIT_WINDOW_MS', 1000)),
    ],

    'retry_backoff_ms' => $retryBackoffMs,

    'idempotency_ttl_seconds' => max(1, (int) env('AD_PLATFORM_IDEMPOTENCY_TTL_SECONDS', 86400)),

    'default_max_effective_cpc_multiplier_warn' => (string) env('AD_PLATFORM_MAX_CPC_MULTIPLIER_WARN', '2.5'),

    'walmart_defaults' => [
        'sp_auto_min_bid' => '0.2000',
        'sp_manual_min_bid' => '0.3000',
        'sb_min_bid' => '0.5000',
        'sv_min_bid' => '0.5000',
        'sp_min_daily_budget' => '10.00',
        'sp_min_total_budget' => '50.00',
        'sb_min_daily_budget' => '50.00',
        'sb_min_total_budget' => '100.00',
        'max_multiplier_pct' => '900.0000',
    ],
];
