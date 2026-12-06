<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Iam;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class PermissionController extends Controller
{
    public function tree(): JsonResponse
    {
        /** @var Collection<int, Permission> $permissions */
        $permissions = Permission::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $tree = $this->buildTree($permissions, null);

        return ApiResponse::success([
            'items' => $tree,
            'tree' => $tree,
        ]);
    }

    /**
     * @param  Collection<int, Permission>  $permissions
     * @return list<array<string, mixed>>
     */
    private function buildTree(Collection $permissions, ?int $parentId): array
    {
        $nodes = [];

        foreach ($permissions->where('parent_id', $parentId) as $permission) {
            $children = $this->buildTree($permissions, (int) $permission->id);

            $node = [
                'id' => (int) $permission->id,
                'name' => $permission->name,
                'type' => $permission->type,
                'parent_id' => $permission->parent_id !== null ? (int) $permission->parent_id : null,
                'route_path' => $permission->route_path,
                'component' => $permission->component,
                'icon' => $permission->icon,
                'sort_order' => (int) $permission->sort_order,
                'i18n_key' => $permission->i18n_key,
            ];

            if ($children !== []) {
                $node['children'] = $children;
            }

            $nodes[] = $node;
        }

        return $nodes;
    }
}
