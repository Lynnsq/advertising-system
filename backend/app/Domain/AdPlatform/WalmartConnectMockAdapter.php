<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform;

use App\Domain\AdPlatform\Contracts\AdapterSyncResult;
use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\Exceptions\IdempotencyConflictException;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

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

    public function fetchExternalChanges(
        int $adAccountId,
        string $syncMode,
        array $localSnapshot,
        array $options = [],
    ): array {
        $fault = $this->resolveFaultMode($options);
        if ($fault === 'reject') {
            throw new PlatformSyncException(
                'Walmart Connect rejected operation: simulated platform validation failure',
                'WALMART_REJECTED',
                $adAccountId,
                1,
            );
        }

        if (($options['skip_rate_limit'] ?? false) !== true) {
            $this->acquireReadRateLimitWithRetry($adAccountId, $options, $fault);
        }

        $nowUtc = $this->nowUtcIso8601();

        if (! empty($options['simulated_changes']) && is_array($options['simulated_changes'])) {
            return $this->normalizeSimulatedChanges($options['simulated_changes'], $nowUtc);
        }

        $normalizedSnapshot = $this->normalizeSnapshotItems($localSnapshot);
        if ($normalizedSnapshot === []) {
            return [];
        }

        $selected = $this->selectDeterministicSnapshotItems($normalizedSnapshot, $syncMode);
        $changesList = [];
        $dssToggleIndex = 0;

        foreach ($selected as $item) {
            $entityType = $item['entity_type'];
            $generatedChanges = $this->buildRealisticChanges($entityType, $item, $dssToggleIndex);

            if ($entityType === 'dss_line_item') {
                $dssToggleIndex++;
            }

            $changesList[] = [
                'entity_type' => $entityType,
                'entity_id' => $item['entity_id'],
                'external_id' => $item['external_id'],
                'changes' => $generatedChanges,
                'external_updated_at' => $nowUtc,
            ];
        }

        return $changesList;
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
    private function acquireReadRateLimitWithRetry(int $adAccountId, array $options, ?string $fault): void
    {
        $backoffs = $this->resolveBackoffMs($options);
        $maxAttempts = 1 + count($backoffs);
        $maxRps = isset($options['max_rps']) && is_numeric($options['max_rps'])
            ? (int) $options['max_rps']
            : null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $acquired = match (true) {
                $fault === 'rate_limit' => false,
                $fault === 'transient_once' && $attempt === 1 => false,
                default => $this->rateLimiter->acquire($adAccountId, $maxRps),
            };

            if ($acquired) {
                return;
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
    }

    /**
     * @param  array<int|string, mixed>  $simulatedChanges
     * @return list<array{
     *     entity_type: string,
     *     entity_id: int|null,
     *     external_id: string|null,
     *     changes: array<string, mixed>,
     *     external_updated_at: string,
     * }>
     */
    private function normalizeSimulatedChanges(array $simulatedChanges, string $defaultUpdatedAt): array
    {
        $normalized = [];

        foreach ($simulatedChanges as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $entityType = $this->normalizeSnapshotEntityType((string) ($entry['entity_type'] ?? 'campaign'));
            $entityId = isset($entry['entity_id']) && is_numeric($entry['entity_id'])
                ? (int) $entry['entity_id']
                : null;
            $externalId = isset($entry['external_id']) && is_string($entry['external_id']) && trim($entry['external_id']) !== ''
                ? trim($entry['external_id'])
                : null;
            $changes = is_array($entry['changes'] ?? null) ? $entry['changes'] : [];
            $externalUpdatedAt = $this->normalizeIsoTimestamp($entry['external_updated_at'] ?? null, $defaultUpdatedAt);

            $normalized[] = [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'external_id' => $externalId,
                'changes' => $changes,
                'external_updated_at' => $externalUpdatedAt,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<int|string, mixed>  $localSnapshot
     * @return list<array<string, mixed>>
     */
    private function normalizeSnapshotItems(array $localSnapshot): array
    {
        $items = [];

        foreach ($localSnapshot as $key => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            if (
                array_key_exists('entity_type', $entry)
                || array_key_exists('entity_id', $entry)
                || array_key_exists('id', $entry)
                || array_key_exists('external_id', $entry)
            ) {
                $type = $this->normalizeSnapshotEntityType((string) ($entry['entity_type'] ?? (is_string($key) ? $key : 'campaign')));
                $entityId = $entry['entity_id'] ?? $entry['id'] ?? null;
                $entry['entity_type'] = $type;
                $entry['entity_id'] = is_numeric($entityId) ? (int) $entityId : null;
                $entry['external_id'] = isset($entry['external_id']) && is_string($entry['external_id']) && trim($entry['external_id']) !== ''
                    ? trim($entry['external_id'])
                    : null;
                $items[] = $entry;

                continue;
            }

            if (is_string($key)) {
                $groupType = $this->normalizeSnapshotEntityType($key);
                foreach ($entry as $subEntry) {
                    if (! is_array($subEntry)) {
                        continue;
                    }

                    $entityId = $subEntry['entity_id'] ?? $subEntry['id'] ?? null;
                    $subEntry['entity_type'] = $this->normalizeSnapshotEntityType((string) ($subEntry['entity_type'] ?? $groupType));
                    $subEntry['entity_id'] = is_numeric($entityId) ? (int) $entityId : null;
                    $subEntry['external_id'] = isset($subEntry['external_id']) && is_string($subEntry['external_id']) && trim($subEntry['external_id']) !== ''
                        ? trim($subEntry['external_id'])
                        : null;
                    $items[] = $subEntry;
                }
            }
        }

        usort($items, static function (array $a, array $b): int {
            return [$a['entity_type'], $a['entity_id'] ?? 0, $a['external_id'] ?? '']
                <=> [$b['entity_type'], $b['entity_id'] ?? 0, $b['external_id'] ?? ''];
        });

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function selectDeterministicSnapshotItems(array $items, string $syncMode): array
    {
        $limit = strtolower(trim($syncMode)) === 'full' ? 5 : 2;
        $priorityOrder = ['campaign', 'ad_group', 'keyword', 'item', 'dss_line_item'];

        /** @var array<string, list<array<string, mixed>>> $grouped */
        $grouped = [];
        foreach ($items as $item) {
            $type = (string) $item['entity_type'];
            $grouped[$type][] = $item;
        }

        $orderedTypes = [];
        foreach ($priorityOrder as $priorityType) {
            if (isset($grouped[$priorityType])) {
                $orderedTypes[] = $priorityType;
            }
        }
        foreach (array_keys($grouped) as $otherType) {
            if (! in_array($otherType, $orderedTypes, true)) {
                $orderedTypes[] = $otherType;
            }
        }

        $selected = [];
        $depth = 0;

        while (count($selected) < $limit) {
            $addedThisRound = false;

            foreach ($orderedTypes as $type) {
                if (isset($grouped[$type][$depth])) {
                    $selected[] = $grouped[$type][$depth];
                    $addedThisRound = true;

                    if (count($selected) >= $limit) {
                        break 2;
                    }
                }
            }

            if (! $addedThisRound) {
                break;
            }

            $depth++;
        }

        return $selected;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function buildRealisticChanges(string $entityType, array $item, int $dssToggleIndex): array
    {
        return match ($entityType) {
            'campaign' => $this->buildCampaignChanges($item),
            'ad_group' => [
                'default_bid' => $this->addDecimal($item['default_bid'] ?? '0.7500', '0.1500', 4),
            ],
            'keyword' => [
                'bid' => $this->addDecimal($item['bid'] ?? '0.8500', '0.1200', 4),
            ],
            'item' => [
                'bid' => $this->addDecimal($item['bid'] ?? '0.6500', '0.1000', 4),
            ],
            'dss_line_item' => $dssToggleIndex % 2 === 0
                ? ['cpm_bid' => $this->addDecimal($item['cpm_bid'] ?? '5.0000', '0.7500', 4)]
                : ['budget' => $this->addDecimal($item['budget'] ?? '500.00', '150.00', 2)],
            default => [
                'status' => strtolower(trim((string) ($item['status'] ?? 'enabled'))) === 'enabled' ? 'paused' : 'enabled',
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function buildCampaignChanges(array $item): array
    {
        $newDailyBudget = $this->addDecimal($item['daily_budget'] ?? '50.00', '12.50', 2);
        $changes = [
            'daily_budget' => $newDailyBudget,
        ];

        if (isset($item['total_budget']) && $item['total_budget'] !== null && $item['total_budget'] !== '') {
            $currentTotal = $this->addDecimal($item['total_budget'], '0.00', 2);
            if (bccomp($newDailyBudget, $currentTotal, 2) > 0) {
                $changes['total_budget'] = $newDailyBudget;
            }
        }

        return $changes;
    }

    private function normalizeSnapshotEntityType(string $rawType): string
    {
        $normalized = strtolower(trim($rawType));

        return match ($normalized) {
            'campaign', 'campaigns', 'ad_campaign', 'ad_campaigns' => 'campaign',
            'ad_group', 'ad_groups' => 'ad_group',
            'item', 'items', 'ad_item', 'ad_items' => 'item',
            'keyword', 'keywords', 'ad_keyword', 'ad_keywords' => 'keyword',
            'dss_line_item', 'dss_line_items' => 'dss_line_item',
            '' => 'campaign',
            default => $normalized,
        };
    }

    private function addDecimal(mixed $current, string $delta, int $scale): string
    {
        $raw = is_int($current) || is_float($current) || is_string($current)
            ? trim((string) $current)
            : '0';

        if ($raw === '' || ! is_numeric($raw)) {
            $raw = '0';
        }

        return bcadd($raw, $delta, $scale);
    }

    private function nowUtcIso8601(): string
    {
        $now = Carbon::now('UTC');

        return $now->toIso8601ZuluString() ?? $now->format('Y-m-d\TH:i:s\Z');
    }

    private function normalizeIsoTimestamp(mixed $rawTimestamp, string $defaultUpdatedAt): string
    {
        if ($rawTimestamp instanceof DateTimeInterface) {
            $dt = Carbon::instance($rawTimestamp)->utc();

            return $dt->toIso8601ZuluString() ?? $dt->format('Y-m-d\TH:i:s\Z');
        }

        if (is_string($rawTimestamp) && trim($rawTimestamp) !== '') {
            try {
                $dt = Carbon::parse(trim($rawTimestamp), 'UTC')->utc();

                return $dt->toIso8601ZuluString() ?? $dt->format('Y-m-d\TH:i:s\Z');
            } catch (Throwable) {
                return $defaultUpdatedAt;
            }
        }

        return $defaultUpdatedAt;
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
                'dss_line_item', 'dss_line_items' => 'WM-DLI',
                default => 'WM-ENT',
            };

        $hash = strtoupper(substr(hash('sha256', "{$mode}:{$entityType}:{$adAccountId}:{$idempotencyKey}"), 0, 12));

        return "{$prefix}-{$adAccountId}-{$hash}";
    }
}
