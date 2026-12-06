<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Domain\Tenancy\TenantContext;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AuditLogger
{
    /**
     * @var list<string>
     */
    private const array SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'secret',
        'token',
        'api_key',
        'client_secret',
        'refresh_token',
        'access_token',
        'credentials_encrypted',
        'webhook_secret',
        'private_key',
        'authorization',
    ];

    /**
     * @var list<string>
     */
    private const array DIFF_IGNORED_KEYS = [
        'created_at',
        'updated_at',
        'deleted_at',
        'remember_token',
        'password',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function log(
        string $module,
        string $action,
        string $auditableType,
        int|string|null $auditableId = null,
        ?array $before = null,
        ?array $after = null,
        string $actorType = 'human',
        string $executionStatus = 'success',
        ?string $errorMessage = null,
        ?int $apiLatencyMs = null,
        ?int $tenantId = null,
        ?User $actor = null,
    ): AuditLog {
        $request = app()->bound('request') ? app('request') : null;
        $request = $request instanceof Request ? $request : null;

        $resolvedActor = $actor;
        if (! $resolvedActor instanceof User && $request !== null) {
            $requestUser = $request->user();
            if ($requestUser instanceof User) {
                $resolvedActor = $requestUser;
            }
        }

        $resolvedTenantId = $tenantId;
        if ($resolvedTenantId === null) {
            if ($this->tenantContext->hasTenant()) {
                $resolvedTenantId = $this->tenantContext->tenantId();
            } elseif (! $this->tenantContext->isPlatformScope() && $resolvedActor instanceof User && ! $resolvedActor->is_platform_admin) {
                $resolvedTenantId = $resolvedActor->tenant_id !== null ? (int) $resolvedActor->tenant_id : null;
            }
        }

        $sanitizedBefore = $before !== null ? $this->redactArray($before) : null;
        $sanitizedAfter = $after !== null ? $this->redactArray($after) : null;
        $diff = $this->computeDiff($sanitizedBefore, $sanitizedAfter);

        $resolvedLatencyMs = $apiLatencyMs;
        if ($resolvedLatencyMs === null && $request !== null) {
            $startedAt = $request->attributes->get('request_started_at');
            if (is_int($startedAt) || is_float($startedAt)) {
                $resolvedLatencyMs = max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));
            }
        }

        $actorName = match (true) {
            $resolvedActor instanceof User => $resolvedActor->name,
            $actorType === 'rule' => 'Automation Rule Engine',
            $actorType === 'external_sync' => 'External Ad Platform Sync',
            default => 'System',
        };

        return AuditLog::query()->create([
            'tenant_id' => $resolvedTenantId,
            'actor_type' => $actorType,
            'user_id' => $resolvedActor?->id,
            'actor_name' => $actorName,
            'module' => $module,
            'action' => $action,
            'auditable_type' => $auditableType,
            'auditable_id' => is_numeric($auditableId) ? (int) $auditableId : null,
            'before_snapshot' => $sanitizedBefore,
            'after_snapshot' => $sanitizedAfter,
            'diff' => $diff,
            'execution_status' => $executionStatus,
            'api_latency_ms' => $resolvedLatencyMs,
            'error_message' => $errorMessage,
            'ip_address' => $request?->ip(),
            'trace_id' => ApiResponse::resolveTraceId(),
            'created_at' => Carbon::now('UTC'),
        ]);
    }

    /**
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function redactArray(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);

            if ($lowerKey === 'dingtalk_webhook_url' || (str_contains($lowerKey, 'webhook') && is_string($value))) {
                $sanitized[$key] = is_string($value) ? $this->redactWebhookUrl($value) : '***REDACTED***';

                continue;
            }

            if ($this->isSensitiveKey($lowerKey)) {
                if (is_array($value)) {
                    $sanitized[$key] = $this->redactAllLeafValues($value);
                } else {
                    $sanitized[$key] = '***REDACTED***';
                }

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->redactArray($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /**
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function redactAllLeafValues(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $sanitized[$key] = is_array($value)
                ? $this->redactAllLeafValues($value)
                : '***REDACTED***';
        }

        return $sanitized;
    }

    private function isSensitiveKey(string $lowerKey): bool
    {
        if (in_array($lowerKey, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        foreach (['secret', 'password', 'api_key', 'client_secret', 'refresh_token', 'access_token', 'credentials_encrypted', 'webhook_secret', 'private_key'] as $needle) {
            if (str_contains($lowerKey, $needle)) {
                return true;
            }
        }

        return str_ends_with($lowerKey, '_token') || str_ends_with($lowerKey, '_key');
    }

    private function redactWebhookUrl(string $url): string
    {
        $redacted = preg_replace_callback(
            '/([?&](?:access_token|token|secret|sign|key)=)([^&]+)/i',
            static fn (array $matches): string => $matches[1].'***REDACTED***',
            $url,
        );

        return is_string($redacted) ? $redacted : '***REDACTED***';
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array<string, array{before: mixed, after: mixed}>|null
     */
    private function computeDiff(?array $before, ?array $after): ?array
    {
        if ($before === null && $after === null) {
            return null;
        }

        $beforeArr = $before ?? [];
        $afterArr = $after ?? [];
        $allKeys = array_unique([...array_keys($beforeArr), ...array_keys($afterArr)]);

        $diff = [];

        foreach ($allKeys as $key) {
            $keyStr = (string) $key;

            if (in_array($keyStr, self::DIFF_IGNORED_KEYS, true)) {
                continue;
            }

            $inBefore = array_key_exists($key, $beforeArr);
            $inAfter = array_key_exists($key, $afterArr);
            $oldValue = $inBefore ? $beforeArr[$key] : null;
            $newValue = $inAfter ? $afterArr[$key] : null;

            if (! $inBefore || ! $inAfter || $oldValue !== $newValue) {
                $diff[$keyStr] = [
                    'before' => $oldValue,
                    'after' => $newValue,
                ];
            }
        }

        return $diff === [] ? null : $diff;
    }
}
