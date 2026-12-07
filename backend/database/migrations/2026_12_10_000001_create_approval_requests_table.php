<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('requester_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('trigger_type', 24);
            $table->string('action_type', 64);
            $table->string('target_summary', 255);
            $table->json('payload');
            $table->string('risk_reason', 500);
            $table->string('status', 24)->default('pending');
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->string('seed_key', 100)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at'], 'approval_requests_tenant_status_created_idx');
            $table->index(['tenant_id', 'trigger_type', 'status'], 'approval_requests_tenant_trigger_status_idx');
            $table->unique(['tenant_id', 'seed_key'], 'approval_requests_tenant_seed_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_requests');
    }
};
