<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform\Exceptions;

use RuntimeException;
use Throwable;

class PlatformRateLimitException extends RuntimeException
{
    public function __construct(
        string $message = 'Ad platform rate limit exceeded',
        public readonly int $adAccountId = 0,
        public readonly int $retryAfterMs = 0,
        public readonly int $attempts = 0,
        int $code = 429,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
