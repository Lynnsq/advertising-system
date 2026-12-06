<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Iam;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Iam\StoreDepartmentRequest;
use App\Http\Requests\Iam\UpdateDepartmentRequest;
use App\Http\Resources\Iam\DepartmentResource;
use App\Models\DataPermissionScope;
use App\Models\Department;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DepartmentController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Department::query()
            ->with('leader:id,name')
            ->withCount('users')
            ->orderBy('sort_order')
            ->orderBy('id');

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $query->where('name', 'like', '%'.trim($keyword).'%');
        }

        $departments = $query->get();

        /** @var list<array<string, mixed>> $flatList */
        $flatList = DepartmentResource::collection($departments)->resolve();
        $tree = $this->buildDepartmentTree($flatList);

        return ApiResponse::success([
            'items' => $flatList,
            'tree' => $tree,
        ]);
    }

    public function store(StoreDepartmentRequest $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $parentId = isset($validated['parent_id']) ? (int) $validated['parent_id'] : null;
        if ($parentId !== null && ! Department::query()->whereKey($parentId)->exists()) {
            throw ValidationException::withMessages([
                'parent_id' => ['Parent department does not exist in current tenant.'],
            ]);
        }

        $leaderUserId = isset($validated['leader_user_id']) ? (int) $validated['leader_user_id'] : null;
        if ($leaderUserId !== null && ! User::query()->whereKey($leaderUserId)->exists()) {
            throw ValidationException::withMessages([
                'leader_user_id' => ['Leader user does not exist in current tenant.'],
            ]);
        }

        /** @var Department $department */
        $department = Department::query()->create([
            'tenant_id' => $tenantId,
            'parent_id' => $parentId,
            'name' => trim((string) $validated['name']),
            'leader_user_id' => $leaderUserId,
            'sort_order' => isset($validated['sort_order']) ? (int) $validated['sort_order'] : 0,
        ]);

        $department->load('leader:id,name')->loadCount('users');

        $this->auditLogger->log(
            module: 'iam',
            action: 'create_department',
            auditableType: Department::class,
            auditableId: $department->id,
            after: $department->toArray(),
        );

        return ApiResponse::success((new DepartmentResource($department))->resolve(), 'ok', 201);
    }

    public function show(int|string $department): JsonResponse
    {
        $record = $this->findDepartment($department);

        if (! $record instanceof Department) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Department not found', 404);
        }

        $record->load('leader:id,name')->loadCount('users');

        return ApiResponse::success((new DepartmentResource($record))->resolve());
    }

    public function update(UpdateDepartmentRequest $request, int|string $department): JsonResponse
    {
        $record = $this->findDepartment($department);

        if (! $record instanceof Department) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Department not found', 404);
        }

        $validated = $request->validated();
        $before = $record->toArray();

        if (array_key_exists('parent_id', $validated) && $validated['parent_id'] !== null) {
            $parentId = (int) $validated['parent_id'];

            if ($parentId === (int) $record->id) {
                throw ValidationException::withMessages([
                    'parent_id' => ['Department cannot be its own parent.'],
                ]);
            }

            if (! Department::query()->whereKey($parentId)->exists()) {
                throw ValidationException::withMessages([
                    'parent_id' => ['Parent department does not exist in current tenant.'],
                ]);
            }

            if (in_array($parentId, $this->collectDescendantIds((int) $record->id), true)) {
                throw ValidationException::withMessages([
                    'parent_id' => ['Parent department cannot be a descendant of this department.'],
                ]);
            }

            $validated['parent_id'] = $parentId;
        }

        if (array_key_exists('leader_user_id', $validated) && $validated['leader_user_id'] !== null) {
            $leaderUserId = (int) $validated['leader_user_id'];
            if (! User::query()->whereKey($leaderUserId)->exists()) {
                throw ValidationException::withMessages([
                    'leader_user_id' => ['Leader user does not exist in current tenant.'],
                ]);
            }

            $validated['leader_user_id'] = $leaderUserId;
        }

        if (isset($validated['name'])) {
            $validated['name'] = trim((string) $validated['name']);
        }

        if (array_key_exists('sort_order', $validated) && $validated['sort_order'] === null) {
            $validated['sort_order'] = 0;
        }

        $record->update($validated);
        $fresh = $record->fresh(['leader:id,name']) ?? $record;
        $fresh->loadCount('users');

        $this->auditLogger->log(
            module: 'iam',
            action: 'update_department',
            auditableType: Department::class,
            auditableId: $record->id,
            before: $before,
            after: $fresh->toArray(),
        );

        return ApiResponse::success((new DepartmentResource($fresh))->resolve());
    }

    public function destroy(int|string $department): JsonResponse
    {
        $record = $this->findDepartment($department);

        if (! $record instanceof Department) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Department not found', 404);
        }

        if ($record->children()->exists()) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Cannot delete department that has child departments',
                409,
            );
        }

        if ($record->users()->exists()) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Cannot delete department that has assigned users',
                409,
            );
        }

        $before = $record->toArray();
        $departmentId = (int) $record->id;

        DB::transaction(static function () use ($record, $departmentId): void {
            DataPermissionScope::query()
                ->where('subject_type', 'department')
                ->where('subject_id', $departmentId)
                ->delete();

            $record->delete();
        });

        $this->auditLogger->log(
            module: 'iam',
            action: 'delete_department',
            auditableType: Department::class,
            auditableId: $departmentId,
            before: $before,
        );

        return ApiResponse::success(null, 'ok');
    }

    private function findDepartment(int|string $department): ?Department
    {
        $idStr = (string) $department;
        if (! ctype_digit($idStr) || (int) $idStr <= 0) {
            return null;
        }

        return Department::query()->find((int) $idStr);
    }

    /**
     * @return list<int>
     */
    private function collectDescendantIds(int $departmentId): array
    {
        $rows = Department::query()->get(['id', 'parent_id']);

        /** @var array<int, list<int>> $childrenMap */
        $childrenMap = [];
        foreach ($rows as $row) {
            if ($row->parent_id !== null) {
                $childrenMap[(int) $row->parent_id][] = (int) $row->id;
            }
        }

        $descendants = [];
        $visited = [$departmentId => true];
        $queue = $childrenMap[$departmentId] ?? [];

        while ($queue !== []) {
            $current = array_shift($queue);
            if ($current === null || isset($visited[$current])) {
                continue;
            }

            $visited[$current] = true;
            $descendants[] = $current;

            foreach ($childrenMap[$current] ?? [] as $childId) {
                if (! isset($visited[$childId])) {
                    $queue[] = $childId;
                }
            }
        }

        return $descendants;
    }

    /**
     * @param  list<array<string, mixed>>  $flatList
     * @return list<array<string, mixed>>
     */
    private function buildDepartmentTree(array $flatList): array
    {
        /** @var array<int, array<string, mixed>> $nodesById */
        $nodesById = [];
        foreach ($flatList as $item) {
            $nodesById[(int) $item['id']] = $item;
        }

        /** @var array<int, list<int>> $childrenByParent */
        $childrenByParent = [];
        $rootIds = [];

        foreach ($flatList as $item) {
            $id = (int) $item['id'];
            $parentId = isset($item['parent_id']) && $item['parent_id'] !== null ? (int) $item['parent_id'] : null;

            if ($parentId !== null && $parentId !== $id && isset($nodesById[$parentId])) {
                $childrenByParent[$parentId][] = $id;
            } else {
                $rootIds[] = $id;
            }
        }

        $buildNodes = function (array $ids) use (&$buildNodes, $nodesById, $childrenByParent): array {
            $result = [];

            foreach ($ids as $id) {
                $node = $nodesById[$id];
                $node['children'] = $buildNodes($childrenByParent[$id] ?? []);
                $result[] = $node;
            }

            return $result;
        };

        return $buildNodes($rootIds);
    }
}
