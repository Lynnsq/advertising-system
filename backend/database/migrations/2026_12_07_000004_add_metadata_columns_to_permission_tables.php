<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableNames = config('permission.table_names');
        $permissionsTable = $tableNames['permissions'] ?? 'permissions';
        $rolesTable = $tableNames['roles'] ?? 'roles';

        Schema::table($permissionsTable, function (Blueprint $table) use ($permissionsTable): void {
            $table->string('type', 16)->default('api')->after('guard_name');
            $table->foreignId('parent_id')->nullable()->after('type')->constrained($permissionsTable)->nullOnDelete();
            $table->string('route_path', 128)->nullable()->after('parent_id');
            $table->string('component', 128)->nullable()->after('route_path');
            $table->string('icon', 64)->nullable()->after('component');
            $table->integer('sort_order')->default(0)->after('icon');
            $table->string('i18n_key', 128)->nullable()->after('sort_order');

            $table->index(['parent_id', 'sort_order'], 'permissions_parent_sort_index');
        });

        Schema::table($rolesTable, function (Blueprint $table): void {
            $table->string('display_name', 128)->nullable()->after('guard_name');
            $table->string('description', 255)->nullable()->after('display_name');
            $table->boolean('is_system')->default(false)->after('description');
        });
    }

    public function down(): void
    {
        $tableNames = config('permission.table_names');
        $permissionsTable = $tableNames['permissions'] ?? 'permissions';
        $rolesTable = $tableNames['roles'] ?? 'roles';

        Schema::table($rolesTable, function (Blueprint $table): void {
            $table->dropColumn([
                'display_name',
                'description',
                'is_system',
            ]);
        });

        Schema::table($permissionsTable, function (Blueprint $table): void {
            $table->dropForeign(['parent_id']);
            $table->dropIndex('permissions_parent_sort_index');
            $table->dropColumn([
                'type',
                'parent_id',
                'route_path',
                'component',
                'icon',
                'sort_order',
                'i18n_key',
            ]);
        });
    }
};
