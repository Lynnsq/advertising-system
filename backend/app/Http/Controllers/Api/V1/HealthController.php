<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Writer\CSV\Writer as OpenSpoutCsvWriter;
use RuntimeException;
use Spatie\Permission\PermissionServiceProvider;
use Throwable;

class HealthController extends Controller
{
    public function show(): JsonResponse
    {
        $databaseCheck = $this->probeDatabase();
        $redisCheck = $this->probeRedis();

        $isHealthy = $databaseCheck['status'] === 'ok' && $redisCheck['status'] === 'ok';
        $teamForeignKey = config('permission.column_names.team_foreign_key');

        $payload = [
            'status' => $isHealthy ? 'healthy' : 'degraded',
            'app' => [
                'name' => (string) config('app.name', 'Advertising System'),
                'env' => (string) config('app.env', 'production'),
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'timezone' => (string) config('app.timezone', 'UTC'),
            ],
            'checks' => [
                'database' => $databaseCheck,
                'redis' => $redisCheck,
            ],
            'extensions' => [
                'pdo_mysql' => extension_loaded('pdo_mysql'),
                'redis' => extension_loaded('redis'),
                'bcmath' => extension_loaded('bcmath'),
                'zip' => extension_loaded('zip'),
                'pcntl' => extension_loaded('pcntl'),
            ],
            'packages' => [
                'sanctum' => class_exists(Sanctum::class),
                'spatie_permission' => [
                    'installed' => class_exists(PermissionServiceProvider::class),
                    'teams' => (bool) config('permission.teams', false),
                    'team_foreign_key' => is_string($teamForeignKey) ? $teamForeignKey : null,
                ],
                'openspout' => class_exists(OpenSpoutCsvWriter::class),
            ],
        ];

        if ($isHealthy) {
            return ApiResponse::success($payload);
        }

        return ApiResponse::error(
            ApiResponse::CODE_INTERNAL_ERROR,
            'Service degraded',
            503,
            $payload,
        );
    }

    /**
     * @return array{status: 'ok'|'error', latency_ms: float, connection: string, error?: string}
     */
    private function probeDatabase(): array
    {
        $connection = (string) config('database.default', 'mysql');
        $start = hrtime(true);

        try {
            DB::select('SELECT 1');

            return [
                'status' => 'ok',
                'latency_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                'connection' => $connection,
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                'connection' => $connection,
                'error' => config('app.debug') ? $e->getMessage() : 'Database connection failed',
            ];
        }
    }

    /**
     * @return array{status: 'ok'|'error', latency_ms: float, connection: string, error?: string}
     */
    private function probeRedis(): array
    {
        $connection = 'default';
        $start = hrtime(true);

        try {
            $pong = Redis::connection()->ping();

            $isPong = $pong === true
                || (is_string($pong) && in_array(strtoupper($pong), ['PONG', '+PONG'], true));

            if (! $isPong) {
                throw new RuntimeException('Unexpected Redis ping response');
            }

            return [
                'status' => 'ok',
                'latency_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                'connection' => $connection,
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                'connection' => $connection,
                'error' => config('app.debug') ? $e->getMessage() : 'Redis connection failed',
            ];
        }
    }
}
