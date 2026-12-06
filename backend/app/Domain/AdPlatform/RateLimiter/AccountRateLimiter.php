<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform\RateLimiter;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

class AccountRateLimiter
{
    private const string ACQUIRE_LUA = <<<'LUA'
local key = KEYS[1]
local window_ms = tonumber(ARGV[1])
local limit = tonumber(ARGV[2])
local member = ARGV[3]

if limit <= 0 then
    return 0
end

local t = redis.call('TIME')
local now_ms = tonumber(t[1]) * 1000 + math.floor(tonumber(t[2]) / 1000)
local window_start = now_ms - window_ms

redis.call('ZREMRANGEBYSCORE', key, '-inf', window_start)
local current = tonumber(redis.call('ZCARD', key))

if current >= limit then
    return 0
end

redis.call('ZADD', key, now_ms, member)
redis.call('PEXPIRE', key, window_ms)

return 1
LUA;

    /**
     * In-process fallback timestamps (ms) used only if Redis is unreachable.
     *
     * @var array<string, list<int>>
     */
    private array $fallbackBuckets = [];

    public function keyForAccount(int $adAccountId): string
    {
        return "ad_platform:rate_limit:account:{$adAccountId}";
    }

    public function acquire(int $adAccountId, ?int $maxRps = null): bool
    {
        $limit = $maxRps ?? (int) config('ad_platform.rate_limit.max_requests_per_second', 10);
        if ($limit <= 0) {
            return false;
        }

        $windowMs = max(1, (int) config('ad_platform.rate_limit.window_ms', 1000));
        $key = $this->keyForAccount($adAccountId);
        $member = sprintf('%d:%s', hrtime(true), bin2hex(random_bytes(4)));

        try {
            $result = Redis::eval(self::ACQUIRE_LUA, 1, $key, $windowMs, $limit, $member);

            return (int) $result === 1;
        } catch (Throwable $e) {
            Log::warning('Redis rate limiter unavailable, falling back to in-memory sliding window.', [
                'ad_account_id' => $adAccountId,
                'exception' => $e->getMessage(),
            ]);

            return $this->acquireInMemoryFallback($key, $windowMs, $limit);
        }
    }

    public function reset(int $adAccountId): void
    {
        $key = $this->keyForAccount($adAccountId);
        unset($this->fallbackBuckets[$key]);

        try {
            Redis::del($key);
        } catch (Throwable $e) {
            Log::warning('Failed to reset Redis rate limiter bucket.', [
                'ad_account_id' => $adAccountId,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function acquireInMemoryFallback(string $key, int $windowMs, int $limit): bool
    {
        $nowMs = intdiv(hrtime(true), 1_000_000);
        $windowStart = $nowMs - $windowMs;

        $timestamps = array_values(array_filter(
            $this->fallbackBuckets[$key] ?? [],
            static fn (int $ts): bool => $ts > $windowStart,
        ));

        if (count($timestamps) >= $limit) {
            $this->fallbackBuckets[$key] = $timestamps;

            return false;
        }

        $timestamps[] = $nowMs;
        $this->fallbackBuckets[$key] = $timestamps;

        return true;
    }
}
