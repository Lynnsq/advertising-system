<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Tenancy\TenantContext;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantSelected
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->tenantContext->hasTenant()) {
            return ApiResponse::error(
                ApiResponse::CODE_VALIDATION_ERROR,
                'Tenant context is required. Please specify a valid X-Tenant-Id header.',
                400,
            );
        }

        return $next($request);
    }
}
