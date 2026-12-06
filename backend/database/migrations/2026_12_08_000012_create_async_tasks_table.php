<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('async_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->string('task_type', 64);
            $table->string('format', 16)->nullable();
            $table->string('idempotency_key', 128)->nullable();
            $table->string('status', 24)->default('pending');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->json('payload')->nullable();
            $table->json('result_summary')->nullable();
            $table->string('file_path', 512)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'idempotency_key'], 'async_tasks_tenant_idempotency_unique');
            $table->index(['tenant_id', 'user_id', 'status', 'created_at'], 'async_tasks_tenant_user_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('async_tasks');
    }
};
