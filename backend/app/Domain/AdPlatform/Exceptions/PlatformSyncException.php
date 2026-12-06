<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform\Exceptions;

use RuntimeException;
use Throwable;

class PlatformSyncException extends RuntimeException
{
    public function __construct(
        string $message = 'Ad platform synchronization failed',
        public readonly string $errorCode = 'PLATFORM_SYNC_FAILED',
        public readonly int $adAccountId = 0,
        public readonly int $attempts = 1,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
