<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform;

use App\Domain\AdPlatform\Contracts\AdapterSyncResult;
use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class WalmartConnectMockAdapter implements AdPlatformAdapterInterface
{
    public function __construct(
        private readonly AccountRateLimiter $rateLimiter,
    ) {}

    public function syncEntity(
        string $entityType,
        int $adAccountId,
        array $payload,
        string $idempotencyKey,
        array $options = [],
    ): AdapterSyncResult {
        return $this->executeWithIdempotencyAndRetry(
            mode: 'entity',
            entityType: $entityType,
            adAccountId: $adAccountId,
            payload: $payload,
            idempotencyKey: $idempotencyKey,
            options: $options,
        );
    }

    public function batchSync(
        string $entityType,
        int $adAccountId,
        array $operations,
        string $idempotencyKey,
        array $options = [],
    ): AdapterSyncResult {
        return $this->executeWithIdempotencyAndRetry(
            mode: 'batch',
            entityType: $entityType,
            adAccountId: $adAccountId,
            payload: ['operations' => array_values($operations)],
            idempotencyKey: $idempotencyKey,
            options: $options,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     */
    private function executeWithIdempotencyAndRetry(
        string $mode,
        string $entityType,
        int $adAccountId,
        array $payload,
        string $idempotencyKey,
        array $options,
    ): AdapterSyncResult {
        $normalizedKey = trim($idempotencyKey);
        if ($normalizedKey === '') {
            throw new InvalidArgumentException('Idempotency key must not be empty.');
        }

        $lockKey = "ad_platform:idem_lock:{$adAccountId}:{$normalizedKey}";
        $resultKey = "ad_platform:idem_res:{$adAccountId}:{$normalizedKey}";

        $lock = Cache::lock($lockKey, 10);
        if (! $lock->get()) {
            throw new IdempotencyConflictException(
                sprintf('Idempotency conflict: key "%s" is already locked for ad account %d.', $normalizedKey, $adAccountId),
                $normalizedKey,
                $adAccountId,
            );
        }

        try {
            $cached = Cache::get($resultKey);
            if ($cached instanceof AdapterSyncResult && $cached->success) {
                return $cached->asReplayed();
            }

            if (is_array($cached) && ($cached['success'] ?? false) === true) {
                return AdapterSyncResult::fromArray($cached)->asReplayed();
            }

            $fault = $this->resolveFaultMode($options);
            if ($fault === 'reject') {
                throw new PlatformSyncException(
                    'Walmart Connect rejected operation: simulated platform validation failure',
                    'WALMART_REJECTED',
                    $adAccountId,
                    1,
                );
            }

            $backoffs = $this->resolveBackoffMs($options);
            $maxAttempts = 1 + count($backoffs);
            $maxRps = isset($options['max_rps']) && is_numeric($options['max_rps'])
                ? (int) $options['max_rps']
                : null;
            $ttlSeconds = max(1, (int) config('ad_platform.idempotency_ttl_seconds', 86400));

            $startedAtNs = hrtime(true);

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $acquired = match (true) {
                    $fault === 'rate_limit' => false,
                    $fault === 'transient_once' && $attempt === 1 => false,
                    default => $this->rateLimiter->acquire($adAccountId, $maxRps),
                };

                if ($acquired) {
                    $latencyMs = max(1, intdiv(hrtime(true) - $startedAtNs, 1_000_000));
                    $externalId = $this->resolveExternalId($mode, $entityType, $adAccountId, $payload, $normalizedKey);

                    $responsePayload = $mode === 'batch'
                        ? [
                            'platform' => 'walmart_connect',
                            'mode' => 'batch',
                            'entity_type' => $entityType,
                            'ad_account_id' => $adAccountId,
                            'external_id' => $externalId,
                            'batch_size' => count((array) ($payload['operations'] ?? [])),
                            'status' => 'accepted',
                        ]
                        : [
                            'platform' => 'walmart_connect',
                            'mode' => 'entity',
                            'entity_type' => $entityType,
                            'ad_account_id' => $adAccountId,
                            'external_id' => $externalId,
                            'status' => 'synced',
                        ];

                    $result = new AdapterSyncResult(
                        success: true,
                        externalId: $externalId,
                        idempotencyKey: $normalizedKey,
                        replayed: false,
                        attempts: $attempt,
                        latencyMs: $latencyMs,
                        responsePayload: $responsePayload,
                    );

                    Cache::put($resultKey, $result->toArray(), $ttlSeconds);

                    return $result;
                }

                $backoffIndex = $attempt - 1;
                if (array_key_exists($backoffIndex, $backoffs)) {
                    $delayMs = max(0, $backoffs[$backoffIndex]);
                    if ($delayMs > 0) {
                        usleep($delayMs * 1000);
                    }

                    continue;
                }

                $retryAfterMs = $backoffs !== [] ? max(0, (int) end($backoffs)) : 1000;
                $message = $fault === 'rate_limit'
                    ? sprintf('Walmart Connect simulated 429 rate limit exceeded for ad account %d after %d attempts.', $adAccountId, $attempt)
                    : sprintf('Walmart Connect rate limit exceeded for ad account %d after %d attempts.', $adAccountId, $attempt);

                throw new PlatformRateLimitException(
                    $message,
                    $adAccountId,
                    $retryAfterMs,
                    $attempt,
                );
            }

            throw new PlatformRateLimitException(
                sprintf('Walmart Connect rate limit exceeded for ad account %d.', $adAccountId),
                $adAccountId,
                $backoffs !== [] ? max(0, (int) end($backoffs)) : 1000,
                $maxAttempts,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveFaultMode(array $options): ?string
    {
        $rawFault = $options['fault'] ?? null;

        if ($rawFault === null && app()->bound('request')) {
            $headerFault = request()->header('X-Mock-Fault');
            if (is_string($headerFault)) {
                $rawFault = $headerFault;
            }
        }

        if (! is_string($rawFault)) {
            return null;
        }

        $normalized = strtolower(trim($rawFault));

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<int>
     */
    private function resolveBackoffMs(array $options): array
    {
        $raw = $options['retry_backoff_ms'] ?? config('ad_platform.retry_backoff_ms', [200, 600, 1800]);
        if (! is_array($raw)) {
            return [200, 600, 1800];
        }

        return array_values(array_map(
            static fn (mixed $ms): int => max(0, (int) $ms),
            $raw,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveExternalId(
        string $mode,
        string $entityType,
        int $adAccountId,
        array $payload,
        string $idempotencyKey,
    ): string {
        if ($mode === 'entity' && isset($payload['external_id']) && is_string($payload['external_id']) && trim($payload['external_id']) !== '') {
            return trim($payload['external_id']);
        }

        $prefix = $mode === 'batch'
            ? 'WM-BATCH'
            : match (strtolower(trim($entityType))) {
                'campaign', 'campaigns', 'ad_campaign', 'ad_campaigns' => 'WM-CMP',
                'ad_group', 'ad_groups' => 'WM-ADG',
                'item', 'items', 'ad_item', 'ad_items' => 'WM-ITM',
                'keyword', 'keywords', 'ad_keyword', 'ad_keywords' => 'WM-KWD',
                'negative_keyword', 'negative_keywords', 'ad_negative_keyword', 'ad_negative_keywords' => 'WM-NGK',
                default => 'WM-ENT',
            };

        $hash = strtoupper(substr(hash('sha256', "{$mode}:{$entityType}:{$adAccountId}:{$idempotencyKey}"), 0, 12));

        return "{$prefix}-{$adAccountId}-{$hash}";
    }
}
