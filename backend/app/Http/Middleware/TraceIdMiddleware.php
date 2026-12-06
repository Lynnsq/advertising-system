<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class TraceIdMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('request_started_at', hrtime(true));

        $incoming = $request->header('X-Trace-Id');
        $traceId = is_string($incoming) && preg_match(ApiResponse::TRACE_ID_PATTERN, $incoming) === 1
            ? $incoming
            : (string) Str::uuid();

        $request->attributes->set('trace_id', $traceId);
        Context::add('trace_id', $traceId);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Trace-Id', $traceId);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        Context::forget('trace_id');
    }
}
