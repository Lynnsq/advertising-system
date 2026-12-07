<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_logs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained('ad_accounts')->cascadeOnDelete();
            $table->string('sync_mode', 24)->default('incremental');
            $table->unsignedInteger('external_changes_count')->default(0);
            $table->unsignedInteger('overwritten_count')->default(0);
            $table->json('conflicts')->nullable();
            $table->string('status', 24)->default('completed');
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('seed_key', 100)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'ad_account_id', 'created_at'], 'reconciliation_logs_tenant_account_created_idx');
            $table->index(['tenant_id', 'status', 'created_at'], 'reconciliation_logs_tenant_status_created_idx');
            $table->unique(['tenant_id', 'seed_key'], 'reconciliation_logs_tenant_seed_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_logs');
    }
};
