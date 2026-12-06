<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform\Exceptions;

use RuntimeException;
use Throwable;

class IdempotencyConflictException extends RuntimeException
{
    public function __construct(
        string $message = 'Idempotency conflict: an identical operation is currently in progress',
        public readonly string $idempotencyKey = '',
        public readonly int $adAccountId = 0,
        int $code = 409,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
