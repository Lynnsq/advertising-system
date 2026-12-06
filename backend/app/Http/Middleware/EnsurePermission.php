<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException('Unauthenticated.');
        }

        if ($user->is_platform_admin) {
            return $next($request);
        }

        $requiredPermissions = [];

        foreach ($permissions as $permissionGroup) {
            foreach (explode('|', $permissionGroup) as $permission) {
                $trimmed = trim($permission);
                if ($trimmed !== '') {
                    $requiredPermissions[] = $trimmed;
                }
            }
        }

        if ($requiredPermissions !== [] && ! $user->hasAnyPermission($requiredPermissions)) {
            throw UnauthorizedException::forPermissions($requiredPermissions);
        }

        return $next($request);
    }
}
