<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureTenantSelected;
use App\Http\Middleware\ResolveTenantContext;
use App\Http\Middleware\TraceIdMiddleware;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToGroup('api', TraceIdMiddleware::class);
        $middleware->alias([
            'tenant.context' => ResolveTenantContext::class,
            'tenant.required' => EnsureTenantSelected::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'permission' => EnsurePermission::class,
        ]);
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenantContext::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantSelected::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePlatformAdmin::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePermission::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request, Throwable $e): bool => $request->is('api')
                || $request->is('api/*')
                || $request->expectsJson()
        );

        $exceptions->render(static function (Throwable $e, Request $request): ?JsonResponse {
            if (! $request->is('api') && ! $request->is('api/*')) {
                return null;
            }

            if ($e instanceof HttpResponseException) {
                return null;
            }

            if ($e instanceof ThrottleRequestsException) {
                return ApiResponse::error(
                    ApiResponse::CODE_RATE_LIMITED,
                    $e->getMessage() !== '' ? $e->getMessage() : 'Too many requests',
                    429,
                )->withHeaders($e->getHeaders());
            }

            return match (true) {
                $e instanceof ValidationException => ApiResponse::error(
                    ApiResponse::CODE_VALIDATION_ERROR,
                    $e->getMessage() !== '' ? $e->getMessage() : 'Validation failed',
                    422,
                    ['errors' => $e->errors()],
                ),
                $e instanceof AuthenticationException => ApiResponse::error(
                    ApiResponse::CODE_UNAUTHENTICATED,
                    $e->getMessage() !== '' ? $e->getMessage() : 'Unauthenticated',
                    401,
                ),
                $e instanceof AuthorizationException,
                $e instanceof UnauthorizedException,
                $e instanceof AccessDeniedHttpException => ApiResponse::error(
                    ApiResponse::CODE_FORBIDDEN,
                    $e->getMessage() !== '' ? $e->getMessage() : 'Forbidden',
                    403,
                ),
                $e instanceof NotFoundHttpException,
                $e instanceof ModelNotFoundException => ApiResponse::error(
                    ApiResponse::CODE_NOT_FOUND,
                    'Resource not found',
                    404,
                ),
                $e instanceof HttpExceptionInterface => ApiResponse::error(
                    match ($e->getStatusCode()) {
                        401 => ApiResponse::CODE_UNAUTHENTICATED,
                        403 => ApiResponse::CODE_FORBIDDEN,
                        404 => ApiResponse::CODE_NOT_FOUND,
                        409 => ApiResponse::CODE_CONFLICT,
                        422 => ApiResponse::CODE_VALIDATION_ERROR,
                        429 => ApiResponse::CODE_RATE_LIMITED,
                        default => $e->getStatusCode() >= 500
                            ? ApiResponse::CODE_INTERNAL_ERROR
                            : ApiResponse::CODE_VALIDATION_ERROR,
                    },
                    $e->getStatusCode() >= 500 && ! config('app.debug')
                        ? 'Internal server error'
                        : ($e->getMessage() !== '' ? $e->getMessage() : 'Request error'),
                    $e->getStatusCode(),
                ),
                default => ApiResponse::error(
                    ApiResponse::CODE_INTERNAL_ERROR,
                    config('app.debug') && $e->getMessage() !== ''
                        ? $e->getMessage()
                        : 'Internal server error',
                    500,
                ),
            };
        });
    })->create();
