<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

class ApiResponse
{
    public const int CODE_OK = 0;

    public const int CODE_VALIDATION_ERROR = 40001;

    public const int CODE_UNAUTHENTICATED = 40101;

    public const int CODE_FORBIDDEN = 40301;

    public const int CODE_NOT_FOUND = 40401;

    public const int CODE_CONFLICT = 40901;

    public const int CODE_RATE_LIMITED = 42901;

    public const int CODE_INTERNAL_ERROR = 50001;

    public const string TRACE_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    /**
     * @param  array<string, mixed>  $extraMeta
     */
    public static function success(
        mixed $data = null,
        string $message = 'ok',
        int $httpStatus = 200,
        array $extraMeta = [],
    ): JsonResponse {
        return self::buildResponse(
            code: self::CODE_OK,
            message: $message,
            data: $data,
            httpStatus: $httpStatus,
            extraMeta: $extraMeta,
        );
    }

    /**
     * @param  array<string, mixed>  $extraMeta
     */
    public static function error(
        int $code,
        string $message,
        int $httpStatus = 400,
        mixed $data = null,
        array $extraMeta = [],
    ): JsonResponse {
        return self::buildResponse(
            code: $code,
            message: $message,
            data: $data,
            httpStatus: $httpStatus,
            extraMeta: $extraMeta,
        );
    }

    public static function resolveTraceId(): string
    {
        $request = app()->bound('request') ? app('request') : null;

        if ($request instanceof Request) {
            $attributeTraceId = $request->attributes->get('trace_id');
            if (is_string($attributeTraceId) && $attributeTraceId !== '') {
                return $attributeTraceId;
            }

            $headerTraceId = $request->header('X-Trace-Id');
            if (is_string($headerTraceId) && preg_match(self::TRACE_ID_PATTERN, $headerTraceId) === 1) {
                $request->attributes->set('trace_id', $headerTraceId);

                return $headerTraceId;
            }
        }

        $contextTraceId = Context::get('trace_id');
        if (is_string($contextTraceId) && $contextTraceId !== '') {
            if ($request instanceof Request) {
                $request->attributes->set('trace_id', $contextTraceId);
            }

            return $contextTraceId;
        }

        $traceId = (string) Str::uuid();
        if ($request instanceof Request) {
            $request->attributes->set('trace_id', $traceId);
        }

        return $traceId;
    }

    /**
     * @param  array<string, mixed>  $extraMeta
     */
    private static function buildResponse(
        int $code,
        string $message,
        mixed $data,
        int $httpStatus,
        array $extraMeta,
    ): JsonResponse {
        $traceId = self::resolveTraceId();

        return response()->json([
            'code' => $code,
            'message' => $message,
            'data' => $data,
            'meta' => [
                'trace_id' => $traceId,
                'timestamp' => Carbon::now('UTC')->toIso8601ZuluString(),
                ...$extraMeta,
            ],
        ], $httpStatus)->header('X-Trace-Id', $traceId);
    }
}
