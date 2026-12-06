<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('tenant_id')->nullable()->after('id')->constrained('tenants')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->after('tenant_id')->constrained('departments')->nullOnDelete();
            $table->boolean('is_platform_admin')->default(false)->after('password');
            $table->string('status', 20)->default('active')->after('is_platform_admin');
            $table->string('locale', 10)->default('zh-CN')->after('status');
            $table->string('theme', 16)->default('light')->after('locale');
            $table->string('timezone', 64)->default('America/Los_Angeles')->after('theme');
            $table->timestamp('last_login_at')->nullable()->after('timezone');
            $table->softDeletes()->after('updated_at');

            $table->index(['tenant_id', 'department_id', 'status'], 'users_tenant_department_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id']);
            $table->dropForeign(['department_id']);
            $table->dropIndex('users_tenant_department_status_index');
            $table->dropSoftDeletes();
            $table->dropColumn([
                'tenant_id',
                'department_id',
                'is_platform_admin',
                'status',
                'locale',
                'theme',
                'timezone',
                'last_login_at',
            ]);
        });
    }
};
