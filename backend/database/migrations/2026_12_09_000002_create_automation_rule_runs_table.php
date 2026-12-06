<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rule_runs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('rule_id')->constrained('automation_rules')->cascadeOnDelete();
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('run_mode', 16);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('executed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->json('preview_items')->nullable();
            $table->string('status', 24)->default('queued');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('seed_key', 128)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'seed_key'], 'automation_rule_runs_tenant_seed_key_unique');
            $table->index(['tenant_id', 'rule_id', 'created_at'], 'automation_rule_runs_tenant_rule_created_idx');
            $table->index(['tenant_id', 'status', 'run_mode'], 'automation_rule_runs_tenant_status_mode_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_rule_runs');
    }
};
