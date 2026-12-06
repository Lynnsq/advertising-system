<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Support\ApiResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_returns_healthy_envelope_and_trace_id(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(200)
            ->assertHeader('X-Trace-Id')
            ->assertJsonStructure([
                'code',
                'message',
                'data' => [
                    'status',
                    'app' => [
                        'name',
                        'env',
                        'php_version',
                        'laravel_version',
                        'timezone',
                    ],
                    'checks' => [
                        'database' => ['status', 'latency_ms', 'connection'],
                        'redis' => ['status', 'latency_ms', 'connection'],
                    ],
                    'extensions' => ['pdo_mysql', 'redis', 'bcmath', 'zip', 'pcntl'],
                    'packages' => [
                        'sanctum',
                        'spatie_permission' => ['installed', 'teams', 'team_foreign_key'],
                        'openspout',
                    ],
                ],
                'meta' => ['trace_id', 'timestamp'],
            ])
            ->assertJson([
                'code' => ApiResponse::CODE_OK,
                'message' => 'ok',
                'data' => [
                    'status' => 'healthy',
                    'app' => [
                        'name' => 'Advertising System',
                        'timezone' => 'UTC',
                    ],
                    'checks' => [
                        'database' => [
                            'status' => 'ok',
                            'connection' => 'mysql',
                        ],
                        'redis' => [
                            'status' => 'ok',
                            'connection' => 'default',
                        ],
                    ],
                    'extensions' => [
                        'pdo_mysql' => true,
                        'redis' => true,
                        'bcmath' => true,
                        'zip' => true,
                        'pcntl' => true,
                    ],
                    'packages' => [
                        'sanctum' => true,
                        'spatie_permission' => [
                            'installed' => true,
                            'teams' => true,
                            'team_foreign_key' => 'tenant_id',
                        ],
                        'openspout' => true,
                    ],
                ],
            ]);

        $headerTraceId = (string) $response->headers->get('X-Trace-Id');
        $this->assertNotSame('', $headerTraceId);
        $this->assertSame($headerTraceId, $response->json('meta.trace_id'));
        $this->assertStringStartsWith('8.4.', (string) $response->json('data.app.php_version'));
        $this->assertStringStartsWith('12.', (string) $response->json('data.app.laravel_version'));
        $this->assertIsNumeric($response->json('data.checks.database.latency_ms'));
        $this->assertIsNumeric($response->json('data.checks.redis.latency_ms'));
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',
            (string) $response->json('meta.timestamp'),
        );
    }

    public function test_health_endpoint_echoes_custom_trace_id_header(): void
    {
        $customTraceId = 'phase0-trace_01.check';

        $response = $this->getJson('/api/v1/health', [
            'X-Trace-Id' => $customTraceId,
        ]);

        $response->assertStatus(200)
            ->assertHeader('X-Trace-Id', $customTraceId)
            ->assertJsonPath('meta.trace_id', $customTraceId);

        $invalidResponse = $this->getJson('/api/v1/health', [
            'X-Trace-Id' => 'invalid trace id <>',
        ]);

        $invalidResponse->assertStatus(200);
        $fallbackTraceId = (string) $invalidResponse->headers->get('X-Trace-Id');
        $this->assertNotSame('invalid trace id <>', $fallbackTraceId);
        $this->assertSame($fallbackTraceId, $invalidResponse->json('meta.trace_id'));
    }

    public function test_unknown_api_endpoint_returns_unified_40401_error_envelope(): void
    {
        $customTraceId = 'trace-404-envelope.test';

        $response = $this->getJson('/api/v1/nonexistent-endpoint', [
            'X-Trace-Id' => $customTraceId,
        ]);

        $response->assertStatus(404)
            ->assertHeader('X-Trace-Id', $customTraceId)
            ->assertJson([
                'code' => ApiResponse::CODE_NOT_FOUND,
                'message' => 'Resource not found',
                'data' => null,
                'meta' => [
                    'trace_id' => $customTraceId,
                ],
            ]);

        $autoResponse = $this->getJson('/api/v1/another-missing-endpoint');
        $autoResponse->assertStatus(404)
            ->assertHeader('X-Trace-Id')
            ->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);

        $autoTraceId = (string) $autoResponse->headers->get('X-Trace-Id');
        $this->assertNotSame('', $autoTraceId);
        $this->assertNotSame($customTraceId, $autoTraceId);
        $this->assertSame($autoTraceId, $autoResponse->json('meta.trace_id'));
    }

    public function test_health_endpoint_returns_503_when_redis_is_unavailable(): void
    {
        Redis::shouldReceive('connection')
            ->once()
            ->andThrow(new RuntimeException('Redis connection refused'));

        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(503)
            ->assertHeader('X-Trace-Id')
            ->assertJson([
                'code' => ApiResponse::CODE_INTERNAL_ERROR,
                'message' => 'Service degraded',
                'data' => [
                    'status' => 'degraded',
                    'checks' => [
                        'database' => [
                            'status' => 'ok',
                        ],
                        'redis' => [
                            'status' => 'error',
                            'connection' => 'default',
                        ],
                    ],
                ],
            ]);

        $this->assertNotEmpty($response->json('data.checks.redis.error'));
        $this->assertSame(
            $response->headers->get('X-Trace-Id'),
            $response->json('meta.trace_id'),
        );
    }

    public function test_spatie_permission_teams_and_bcmath_configuration(): void
    {
        $this->assertTrue((bool) config('permission.teams'));
        $this->assertSame('tenant_id', config('permission.column_names.team_foreign_key'));
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
        $this->assertTrue(Schema::hasColumn('roles', 'tenant_id'));
        $this->assertTrue(Schema::hasColumn('model_has_roles', 'tenant_id'));
        $this->assertTrue(Schema::hasColumn('model_has_permissions', 'tenant_id'));

        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('utf8mb4', config('database.connections.mysql.charset'));
        $this->assertSame('utf8mb4_unicode_ci', config('database.connections.mysql.collation'));
        $this->assertSame('InnoDB', config('database.connections.mysql.engine'));
        $this->assertSame('phpredis', config('database.redis.client'));
        $this->assertSame('redis', config('queue.connections.redis.driver'));

        $this->assertSame('0.30', bcadd('0.10', '0.20', 2));
        $this->assertSame('3.1500', bcmul(bcmul('1.50', '1.50', 4), '1.40', 4));
        $this->assertSame('25.00', bcdiv('100.00', '4.00', 2));
    }
}
