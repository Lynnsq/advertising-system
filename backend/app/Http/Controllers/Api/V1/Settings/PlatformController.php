<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdatePlatformRequest;
use App\Http\Resources\Settings\AdPlatformResource;
use App\Models\AdPlatform;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AdPlatform::query();

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('code', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhere('adapter_class', 'like', $term);
            });
        }

        $isEnabled = $request->query('is_enabled');
        if ($isEnabled !== null && $isEnabled !== '') {
            $parsed = filter_var($isEnabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $query->where('is_enabled', $parsed);
            }
        }

        $platforms = $query->orderBy('id')->get();

        return ApiResponse::success([
            'items' => AdPlatformResource::collection($platforms)->resolve(),
        ]);
    }

    public function update(UpdatePlatformRequest $request, string $platform): JsonResponse
    {
        if (! ctype_digit($platform) || (int) $platform <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Ad platform not found', 404);
        }

        $model = AdPlatform::query()->find((int) $platform);

        if (! $model instanceof AdPlatform) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Ad platform not found', 404);
        }

        $validated = $request->validated();
        $before = $model->toArray();

        $model->update($validated);
        $fresh = $model->fresh() ?? $model;

        $this->tenantContext->runWithoutTenantScope(function () use ($model, $before, $fresh): void {
            $this->auditLogger->log(
                module: 'settings',
                action: 'update_platform',
                auditableType: AdPlatform::class,
                auditableId: $model->id,
                before: $before,
                after: $fresh->toArray(),
            );
        });

        return ApiResponse::success((new AdPlatformResource($fresh))->resolve());
    }
}
