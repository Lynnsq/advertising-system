<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantRoleProvisioner;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreTenantRequest;
use App\Http\Requests\Admin\UpdateTenantRequest;
use App\Http\Resources\Admin\TenantResource;
use App\Models\Tenant;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantController extends Controller
{
    public function __construct(
        private readonly TenantRoleProvisioner $roleProvisioner,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Tenant::query();

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('code', 'like', $term)
                    ->orWhere('name', 'like', $term);
            });
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy('id')->paginate($perPage);

        return ApiResponse::success([
            'items' => TenantResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreTenantRequest $request): JsonResponse
    {
        $validated = $request->validated();

        /** @var Tenant $tenant */
        $tenant = DB::transaction(function () use ($validated): Tenant {
            $tenant = Tenant::query()->create([
                'code' => strtolower((string) $validated['code']),
                'name' => $validated['name'],
                'status' => $validated['status'] ?? 'active',
                'default_currency' => strtoupper((string) ($validated['default_currency'] ?? 'USD')),
                'default_timezone' => $validated['default_timezone'] ?? 'America/Los_Angeles',
                'settings' => $validated['settings'] ?? null,
            ]);

            $this->roleProvisioner->provisionDefaults($tenant);

            return $tenant;
        });

        $this->auditLogger->log(
            module: 'platform',
            action: 'create_tenant',
            auditableType: Tenant::class,
            auditableId: $tenant->id,
            after: $tenant->toArray(),
        );

        return ApiResponse::success((new TenantResource($tenant))->resolve(), 'ok', 201);
    }

    public function show(Tenant $tenant): JsonResponse
    {
        return ApiResponse::success((new TenantResource($tenant))->resolve());
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validated();
        $before = $tenant->toArray();

        if (isset($validated['code'])) {
            $validated['code'] = strtolower((string) $validated['code']);
        }

        if (isset($validated['default_currency'])) {
            $validated['default_currency'] = strtoupper((string) $validated['default_currency']);
        }

        if (array_key_exists('settings', $validated) && is_array($validated['settings'])) {
            $validated['settings'] = $this->mergePreservingMaskedSecrets(
                is_array($tenant->settings) ? $tenant->settings : [],
                $validated['settings'],
            );
        }

        $tenant->update($validated);
        $freshTenant = $tenant->fresh() ?? $tenant;

        $this->auditLogger->log(
            module: 'platform',
            action: 'update_tenant',
            auditableType: Tenant::class,
            auditableId: $tenant->id,
            before: $before,
            after: $freshTenant->toArray(),
        );

        return ApiResponse::success((new TenantResource($freshTenant))->resolve());
    }

    public function destroy(Tenant $tenant): JsonResponse
    {
        $before = $tenant->toArray();
        $tenantId = $tenant->id;

        $tenant->delete();

        $this->auditLogger->log(
            module: 'platform',
            action: 'delete_tenant',
            auditableType: Tenant::class,
            auditableId: $tenantId,
            before: $before,
        );

        return ApiResponse::success(null, 'ok');
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergePreservingMaskedSecrets(array $existing, array $incoming): array
    {
        $merged = $incoming;

        foreach ($incoming as $key => $value) {
            $lowerKey = strtolower((string) $key);

            if (is_array($value) && isset($existing[$key]) && is_array($existing[$key])) {
                $merged[$key] = $this->mergePreservingMaskedSecrets($existing[$key], $value);

                continue;
            }

            if (is_string($value) && str_contains($value, '****') && isset($existing[$key]) && is_string($existing[$key])) {
                if (str_contains($lowerKey, 'webhook') || str_contains($lowerKey, 'secret') || str_contains($lowerKey, 'token')) {
                    $merged[$key] = $existing[$key];
                }
            }
        }

        return $merged;
    }
}
