<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform\Contracts;

interface AdPlatformAdapterInterface
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     */
    public function syncEntity(
        string $entityType,
        int $adAccountId,
        array $payload,
        string $idempotencyKey,
        array $options = [],
    ): AdapterSyncResult;

    /**
     * @param  array<int|string, array<string, mixed>>  $operations
     * @param  array<string, mixed>  $options
     */
    public function batchSync(
        string $entityType,
        int $adAccountId,
        array $operations,
        string $idempotencyKey,
        array $options = [],
    ): AdapterSyncResult;
}
