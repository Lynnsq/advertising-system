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
        'dss_min_daily_budget' => '25.00',
        'dss_min_total_budget' => '50.00',
        'dss_min_cpm_bid' => '2.0000',
        'dss_min_line_item_budget' => '50.00',
        'max_multiplier_pct' => '900.0000',
    ],

    'dayparting' => [
        'min_multiplier' => '0.1000',
        'max_multiplier' => '3.0000',
        'supported_timezones' => [
            'America/Los_Angeles',
            'America/New_York',
        ],
    ],

    'creatives' => [
        'sb_banner' => [
            'min_width' => 1200,
            'min_height' => 628,
            'max_headline_length' => 45,
            'max_brand_name_length' => 35,
            'max_file_size_kb' => 5120,
            'allowed_formats' => ['jpg', 'jpeg', 'png'],
            'require_logo_url' => true,
            'require_https_urls' => true,
        ],
        'sv_video' => [
            'min_width' => 1280,
            'min_height' => 720,
            'aspect_ratio' => '16:9',
            'min_duration_sec' => 6,
            'max_duration_sec' => 45,
            'max_file_size_kb' => 512000,
            'allowed_formats' => ['mp4', 'mov'],
            'require_https_urls' => true,
        ],
        'dss_display' => [
            'allowed_sizes' => ['300x250', '728x90', '970x250', '320x50', '160x600', '300x600', '1200x628'],
            'max_headline_length' => 60,
            'max_brand_name_length' => 35,
            'max_file_size_kb' => 5120,
            'allowed_formats' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
            'require_https_urls' => true,
        ],
        'prohibited_claims' => [
            '#1',
            'best seller',
            'bestseller',
            'guaranteed',
            'miracle',
            '100% free',
            'cure',
        ],
    ],
];
