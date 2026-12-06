<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 180);
            $table->string('description', 500)->nullable();
            $table->string('entity_type', 24);
            $table->json('scope_filter')->nullable();
            $table->json('conditions');
            $table->json('actions');
            $table->string('execution_mode', 16)->default('dry_run');
            $table->string('schedule_cron', 64)->default('0 * * * *');
            $table->unsignedSmallInteger('cooldown_hours')->default(24);
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->string('seed_key', 128)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'seed_key'], 'automation_rules_tenant_seed_key_unique');
            $table->index(['tenant_id', 'entity_type', 'is_enabled'], 'automation_rules_tenant_entity_enabled_idx');
            $table->index(['tenant_id', 'execution_mode', 'is_enabled'], 'automation_rules_tenant_mode_enabled_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_rules');
    }
};
