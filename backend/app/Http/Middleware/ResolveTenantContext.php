<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantContext
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenantContext->reset();

        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if ($user->status !== 'active') {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'User account is inactive', 403);
        }

        $rawHeader = $request->header('X-Tenant-Id');
        $trimmedHeader = is_string($rawHeader) ? trim($rawHeader) : '';
        $hasHeader = $trimmedHeader !== '';

        if ($user->is_platform_admin) {
            if ($hasHeader) {
                if (! ctype_digit($trimmedHeader) || (int) $trimmedHeader <= 0) {
                    return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Invalid X-Tenant-Id header', 400);
                }

                $tenant = Tenant::query()->find((int) $trimmedHeader);

                if (! $tenant instanceof Tenant) {
                    return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Tenant not found', 404);
                }

                $this->tenantContext->setTenant($tenant);
            } else {
                $this->tenantContext->enterPlatformScope();
            }
        } else {
            if ($user->tenant_id === null) {
                $this->tenantContext->enforce();

                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'User is not assigned to any tenant', 403);
            }

            if ($hasHeader && (! ctype_digit($trimmedHeader) || (int) $trimmedHeader !== (int) $user->tenant_id)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Cross-tenant access is forbidden', 403);
            }

            $tenant = Tenant::query()->find((int) $user->tenant_id);

            if (! $tenant instanceof Tenant || $tenant->status !== 'active') {
                $this->tenantContext->enforce();

                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Tenant is inactive or unavailable', 403);
            }

            $this->tenantContext->setTenant($tenant);
        }

        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');

        /** @var Response $response */
        $response = $next($request);

        if ($this->tenantContext->hasTenant()) {
            $response->headers->set('X-Tenant-Id', (string) $this->tenantContext->tenantId());
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tenantContext->reset();
    }
}
