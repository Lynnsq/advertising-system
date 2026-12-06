<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform\Contracts;

final readonly class AdapterSyncResult
{
    /**
     * @param  array<string, mixed>  $responsePayload
     */
    public function __construct(
        public bool $success,
        public ?string $externalId,
        public string $idempotencyKey,
        public bool $replayed = false,
        public int $attempts = 1,
        public int $latencyMs = 0,
        public array $responsePayload = [],
        public ?string $errorMessage = null,
        public ?string $errorCode = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $responsePayload = $data['response_payload'] ?? [];

        return new self(
            success: (bool) ($data['success'] ?? false),
            externalId: isset($data['external_id']) && is_string($data['external_id']) ? $data['external_id'] : null,
            idempotencyKey: (string) ($data['idempotency_key'] ?? ''),
            replayed: (bool) ($data['replayed'] ?? false),
            attempts: (int) ($data['attempts'] ?? 1),
            latencyMs: (int) ($data['latency_ms'] ?? 0),
            responsePayload: is_array($responsePayload) ? $responsePayload : [],
            errorMessage: isset($data['error_message']) && is_string($data['error_message']) ? $data['error_message'] : null,
            errorCode: isset($data['error_code']) && is_string($data['error_code']) ? $data['error_code'] : null,
        );
    }

    public function asReplayed(): self
    {
        return new self(
            success: $this->success,
            externalId: $this->externalId,
            idempotencyKey: $this->idempotencyKey,
            replayed: true,
            attempts: $this->attempts,
            latencyMs: $this->latencyMs,
            responsePayload: $this->responsePayload,
            errorMessage: $this->errorMessage,
            errorCode: $this->errorCode,
        );
    }

    /**
     * @return array{
     *     success: bool,
     *     external_id: ?string,
     *     idempotency_key: string,
     *     replayed: bool,
     *     attempts: int,
     *     latency_ms: int,
     *     response_payload: array<string, mixed>,
     *     error_message: ?string,
     *     error_code: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'external_id' => $this->externalId,
            'idempotency_key' => $this->idempotencyKey,
            'replayed' => $this->replayed,
            'attempts' => $this->attempts,
            'latency_ms' => $this->latencyMs,
            'response_payload' => $this->responsePayload,
            'error_message' => $this->errorMessage,
            'error_code' => $this->errorCode,
        ];
    }
}
