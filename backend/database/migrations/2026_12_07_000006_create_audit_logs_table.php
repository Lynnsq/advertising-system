<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('actor_type', 24)->default('human');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 128);
            $table->string('module', 64);
            $table->string('action', 64);
            $table->string('auditable_type', 128);
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->json('before_snapshot')->nullable();
            $table->json('after_snapshot')->nullable();
            $table->json('diff')->nullable();
            $table->string('execution_status', 24)->default('success');
            $table->unsignedInteger('api_latency_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('trace_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at'], 'audit_logs_tenant_created_at_index');
            $table->index(['tenant_id', 'auditable_type', 'auditable_id'], 'audit_logs_tenant_auditable_index');
            $table->index(['tenant_id', 'actor_type'], 'audit_logs_tenant_actor_type_index');
            $table->index('trace_id', 'audit_logs_trace_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
