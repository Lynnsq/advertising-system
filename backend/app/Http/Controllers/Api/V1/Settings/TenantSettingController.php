<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateTenantSettingRequest;
use App\Http\Resources\Admin\TenantResource;
use App\Models\Tenant;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class TenantSettingController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function show(): JsonResponse
    {
        $tenant = $this->tenantContext->tenant();

        if (! $tenant instanceof Tenant) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Tenant not found', 404);
        }

        return ApiResponse::success((new TenantResource($tenant))->resolve());
    }

    public function update(UpdateTenantSettingRequest $request): JsonResponse
    {
        $tenant = $this->tenantContext->tenant();

        if (! $tenant instanceof Tenant) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Tenant not found', 404);
        }

        $validated = $request->validated();
        $before = $tenant->toArray();

        if (array_key_exists('settings', $validated) && is_array($validated['settings'])) {
            $validated['settings'] = $this->mergePreservingMaskedSecrets(
                is_array($tenant->settings) ? $tenant->settings : [],
                $validated['settings'],
            );
        }

        $tenant->update($validated);
        $freshTenant = $tenant->fresh() ?? $tenant;

        $this->auditLogger->log(
            module: 'settings',
            action: 'update_tenant_settings',
            auditableType: Tenant::class,
            auditableId: $tenant->id,
            before: $before,
            after: $freshTenant->toArray(),
        );

        return ApiResponse::success((new TenantResource($freshTenant))->resolve());
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergePreservingMaskedSecrets(array $existing, array $incoming): array
    {
        $merged = $existing;

        foreach ($incoming as $key => $value) {
            $lowerKey = strtolower((string) $key);

            if (is_array($value) && isset($existing[$key]) && is_array($existing[$key])) {
                $merged[$key] = $this->mergePreservingMaskedSecrets($existing[$key], $value);

                continue;
            }

            if (
                is_string($value)
                && (str_contains($value, '****') || preg_match('/^\*+$/', $value) === 1)
                && isset($existing[$key])
                && is_string($existing[$key])
                && (
                    str_contains($lowerKey, 'webhook')
                    || str_contains($lowerKey, 'secret')
                    || str_contains($lowerKey, 'token')
                    || str_contains($lowerKey, 'password')
                    || str_contains($lowerKey, 'key')
                )
            ) {
                $merged[$key] = $existing[$key];

                continue;
            }

            $merged[$key] = $value;
        }

        return $merged;
    }
}
