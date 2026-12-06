<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreCredentialRequest;
use App\Http\Requests\Settings\UpdateCredentialRequest;
use App\Http\Resources\Settings\CredentialResource;
use App\Models\PlatformCredential;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

class CredentialController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = PlatformCredential::query()->with('platform');

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('name', 'like', $term)
                    ->orWhere('auth_type', 'like', $term);
            });
        }

        $platformId = $request->query('platform_id');
        if (is_numeric($platformId) && (int) $platformId > 0) {
            $query->where('platform_id', (int) $platformId);
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => CredentialResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreCredentialRequest $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $cleanCredentials = $this->normalizeCredentialMap($validated['credentials']);
        $expiresAt = isset($validated['expires_at']) && $validated['expires_at'] !== null
            ? Carbon::parse((string) $validated['expires_at'])->utc()
            : null;

        $credential = PlatformCredential::query()->create([
            'tenant_id' => $tenantId,
            'platform_id' => (int) $validated['platform_id'],
            'name' => $validated['name'],
            'auth_type' => $validated['auth_type'],
            'credentials_encrypted' => $cleanCredentials,
            'status' => $validated['status'] ?? 'active',
            'expires_at' => $expiresAt,
        ]);

        $credential->load('platform');

        $this->auditLogger->log(
            module: 'settings',
            action: 'create_credential',
            auditableType: PlatformCredential::class,
            auditableId: $credential->id,
            after: [
                ...$credential->toArray(),
                'credential_keys' => array_keys($cleanCredentials),
            ],
        );

        return ApiResponse::success((new CredentialResource($credential))->resolve(), 'ok', 201);
    }

    public function show(string $credential): JsonResponse
    {
        $record = $this->findTenantCredential($credential);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        return ApiResponse::success((new CredentialResource($record))->resolve());
    }

    public function update(UpdateCredentialRequest $request, string $credential): JsonResponse
    {
        $record = $this->findTenantCredential($credential);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        $validated = $request->validated();
        $existingCredentials = $this->extractExistingCredentials($record);
        $before = [
            ...$record->toArray(),
            'credential_keys' => array_keys($existingCredentials),
        ];

        $updatePayload = [];

        foreach (['platform_id', 'name', 'auth_type', 'status'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updatePayload[$field] = $validated[$field];
            }
        }

        if (array_key_exists('expires_at', $validated)) {
            $updatePayload['expires_at'] = $validated['expires_at'] !== null
                ? Carbon::parse((string) $validated['expires_at'])->utc()
                : null;
        }

        $mergedCredentials = $existingCredentials;
        if (array_key_exists('credentials', $validated) && is_array($validated['credentials'])) {
            $mergedCredentials = $this->mergePreservingMaskedCredentials(
                $existingCredentials,
                $validated['credentials'],
            );
            $updatePayload['credentials_encrypted'] = $mergedCredentials;
        }

        $record->update($updatePayload);
        $fresh = $record->fresh(['platform']) ?? $record;

        $this->auditLogger->log(
            module: 'settings',
            action: 'update_credential',
            auditableType: PlatformCredential::class,
            auditableId: $record->id,
            before: $before,
            after: [
                ...$fresh->toArray(),
                'credential_keys' => array_keys($mergedCredentials),
            ],
        );

        return ApiResponse::success((new CredentialResource($fresh))->resolve());
    }

    public function destroy(string $credential): JsonResponse
    {
        $record = $this->findTenantCredential($credential);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        $inUse = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): bool => $record->adAccounts()->exists(),
        );

        if ($inUse) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Cannot delete credential while ad accounts are still referencing it',
                409,
            );
        }

        $before = $record->toArray();
        $credentialId = $record->id;

        $record->delete();

        $this->auditLogger->log(
            module: 'settings',
            action: 'delete_credential',
            auditableType: PlatformCredential::class,
            auditableId: $credentialId,
            before: $before,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function test(string $credential): JsonResponse
    {
        $record = $this->findTenantCredential($credential);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        $startedAt = hrtime(true);
        $before = $record->toArray();

        $valid = $record->isValidForMockTest();
        $checkedAt = Carbon::now('UTC');

        $nextStatus = match (true) {
            $valid => 'active',
            $record->status === 'expired' => 'expired',
            $record->expires_at !== null && $record->expires_at->isPast() => 'expired',
            $record->status === 'inactive' => 'inactive',
            default => 'invalid',
        };

        $record->forceFill([
            'status' => $nextStatus,
            'last_verified_at' => $checkedAt,
        ])->save();

        $fresh = $record->fresh(['platform']) ?? $record;
        $latencyMs = max(1, (int) round((hrtime(true) - $startedAt) / 1_000_000));

        $message = match (true) {
            $valid => 'Connectivity check succeeded',
            $nextStatus === 'expired' => 'Credential is expired',
            $nextStatus === 'inactive' => 'Credential is inactive',
            default => 'Credential verification failed',
        };

        $this->auditLogger->log(
            module: 'settings',
            action: 'test_credential',
            auditableType: PlatformCredential::class,
            auditableId: $record->id,
            before: $before,
            after: $fresh->toArray(),
            executionStatus: $valid ? 'success' : 'failed',
            errorMessage: $valid ? null : $message,
            apiLatencyMs: $latencyMs,
        );

        return ApiResponse::success([
            'success' => $valid,
            'status' => $fresh->status,
            'message' => $message,
            'checked_at' => $checkedAt->toIso8601ZuluString(),
            'latency_ms' => $latencyMs,
            'credential' => (new CredentialResource($fresh))->resolve(),
        ]);
    }

    private function findTenantCredential(string $rawCredentialId): PlatformCredential|JsonResponse
    {
        if (! ctype_digit($rawCredentialId) || (int) $rawCredentialId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Credential not found', 404);
        }

        $record = PlatformCredential::query()
            ->with('platform')
            ->find((int) $rawCredentialId);

        if (! $record instanceof PlatformCredential) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Credential not found', 404);
        }

        return $record;
    }

    /**
     * @return array<string, string>
     */
    private function extractExistingCredentials(PlatformCredential $credential): array
    {
        try {
            $raw = $credential->credentials_encrypted;

            return is_array($raw) ? $this->normalizeCredentialMap($raw) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string|int, mixed>  $values
     * @return array<string, string>
     */
    private function normalizeCredentialMap(array $values): array
    {
        $normalized = [];

        foreach ($values as $key => $value) {
            if (! is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            if ($trimmed !== '') {
                $normalized[(string) $key] = $trimmed;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, string>  $existing
     * @param  array<string|int, mixed>  $incoming
     * @return array<string, string>
     */
    private function mergePreservingMaskedCredentials(array $existing, array $incoming): array
    {
        $merged = $existing;

        foreach ($incoming as $key => $value) {
            if (! is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            $stringKey = (string) $key;

            if ($trimmed === '') {
                continue;
            }

            if ((str_contains($trimmed, '****') || preg_match('/^\*+$/', $trimmed) === 1) && array_key_exists($stringKey, $existing)) {
                continue;
            }

            $merged[$stringKey] = $trimmed;
        }

        return $merged;
    }
}
