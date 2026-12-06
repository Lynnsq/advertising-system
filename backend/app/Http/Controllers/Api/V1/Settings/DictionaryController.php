<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreDictionaryRequest;
use App\Http\Requests\Settings\UpdateDictionaryRequest;
use App\Http\Resources\Settings\SystemDictionaryResource;
use App\Models\SystemDictionary;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DictionaryController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = SystemDictionary::forTenant($this->tenantContext->tenantId());

        $groupCode = $request->query('group_code');
        if (is_string($groupCode) && trim($groupCode) !== '') {
            $query->where('group_code', trim($groupCode));
        }

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('group_code', 'like', $term)
                    ->orWhere('item_key', 'like', $term)
                    ->orWhere('label_zh', 'like', $term)
                    ->orWhere('label_en', 'like', $term);
            });
        }

        $isActive = $request->query('is_active');
        if ($isActive !== null && $isActive !== '') {
            $parsed = filter_var($isActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $query->where('is_active', $parsed);
            }
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query
            ->orderBy('group_code')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($perPage);

        return ApiResponse::success([
            'items' => SystemDictionaryResource::collection($paginator->items())->resolve(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreDictionaryRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $wantsGlobal = $request->boolean('is_global') || ! $this->tenantContext->hasTenant();

        if ($wantsGlobal && ! $user->is_platform_admin) {
            return ApiResponse::error(
                ApiResponse::CODE_FORBIDDEN,
                'Only platform administrators can create global dictionaries',
                403,
            );
        }

        $targetTenantId = $wantsGlobal ? null : $this->tenantContext->tenantId();
        $groupCode = (string) $validated['group_code'];
        $itemKey = (string) $validated['item_key'];

        if ($this->dictionaryKeyExists($targetTenantId, $groupCode, $itemKey)) {
            return ApiResponse::error(
                ApiResponse::CODE_VALIDATION_ERROR,
                'Dictionary item key already exists in this group',
                422,
                ['errors' => ['item_key' => ['The item key has already been taken for this group.']]],
            );
        }

        $record = SystemDictionary::query()->create([
            'tenant_id' => $targetTenantId,
            'group_code' => $groupCode,
            'item_key' => $itemKey,
            'label_zh' => $validated['label_zh'],
            'label_en' => $validated['label_en'],
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'extra' => $validated['extra'] ?? null,
        ]);

        $logCallback = function () use ($record, $targetTenantId): void {
            $this->auditLogger->log(
                module: 'settings',
                action: 'create_dictionary',
                auditableType: SystemDictionary::class,
                auditableId: $record->id,
                after: $record->toArray(),
                tenantId: $targetTenantId,
            );
        };

        if ($targetTenantId === null) {
            $this->tenantContext->runWithoutTenantScope($logCallback);
        } else {
            $logCallback();
        }

        return ApiResponse::success((new SystemDictionaryResource($record))->resolve(), 'ok', 201);
    }

    public function update(UpdateDictionaryRequest $request, string $dictionary): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = $this->findAccessibleDictionary($user, $dictionary);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        $validated = $request->validated();
        $nextGroupCode = (string) ($validated['group_code'] ?? $record->group_code);
        $nextItemKey = (string) ($validated['item_key'] ?? $record->item_key);

        if ($this->dictionaryKeyExists($record->tenant_id, $nextGroupCode, $nextItemKey, $record->id)) {
            return ApiResponse::error(
                ApiResponse::CODE_VALIDATION_ERROR,
                'Dictionary item key already exists in this group',
                422,
                ['errors' => ['item_key' => ['The item key has already been taken for this group.']]],
            );
        }

        $before = $record->toArray();
        $record->update($validated);
        $fresh = $record->fresh() ?? $record;

        $logCallback = function () use ($record, $before, $fresh): void {
            $this->auditLogger->log(
                module: 'settings',
                action: 'update_dictionary',
                auditableType: SystemDictionary::class,
                auditableId: $record->id,
                before: $before,
                after: $fresh->toArray(),
                tenantId: $record->tenant_id,
            );
        };

        if ($record->tenant_id === null) {
            $this->tenantContext->runWithoutTenantScope($logCallback);
        } else {
            $logCallback();
        }

        return ApiResponse::success((new SystemDictionaryResource($fresh))->resolve());
    }

    public function destroy(Request $request, string $dictionary): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = $this->findAccessibleDictionary($user, $dictionary);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        $before = $record->toArray();
        $recordId = $record->id;
        $recordTenantId = $record->tenant_id;

        $record->delete();

        $logCallback = function () use ($recordId, $before, $recordTenantId): void {
            $this->auditLogger->log(
                module: 'settings',
                action: 'delete_dictionary',
                auditableType: SystemDictionary::class,
                auditableId: $recordId,
                before: $before,
                tenantId: $recordTenantId,
            );
        };

        if ($recordTenantId === null) {
            $this->tenantContext->runWithoutTenantScope($logCallback);
        } else {
            $logCallback();
        }

        return ApiResponse::success(null, 'ok');
    }

    private function findAccessibleDictionary(User $user, string $rawDictionaryId): SystemDictionary|JsonResponse
    {
        if (! ctype_digit($rawDictionaryId) || (int) $rawDictionaryId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Dictionary item not found', 404);
        }

        $record = SystemDictionary::query()->find((int) $rawDictionaryId);

        if (! $record instanceof SystemDictionary) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Dictionary item not found', 404);
        }

        if ($record->tenant_id === null) {
            if (! $user->is_platform_admin) {
                return ApiResponse::error(
                    ApiResponse::CODE_FORBIDDEN,
                    'Only platform administrators can manage global dictionaries',
                    403,
                );
            }

            return $record;
        }

        if ($this->tenantContext->hasTenant() && (int) $record->tenant_id !== (int) $this->tenantContext->tenantId()) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Dictionary item not found', 404);
        }

        if (! $this->tenantContext->hasTenant() && ! $user->is_platform_admin) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient scope to manage dictionary item', 403);
        }

        return $record;
    }

    private function dictionaryKeyExists(?int $tenantId, string $groupCode, string $itemKey, ?int $ignoreId = null): bool
    {
        $query = SystemDictionary::query()
            ->where('group_code', $groupCode)
            ->where('item_key', $itemKey);

        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }
}
