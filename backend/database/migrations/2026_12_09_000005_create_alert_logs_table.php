<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_logs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('alert_rule_id')->nullable()->constrained('alert_rules')->nullOnDelete();
            $table->foreignId('ad_account_id')->nullable()->constrained('ad_accounts')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('ad_campaigns')->nullOnDelete();
            $table->string('metric_type', 24);
            $table->string('severity', 16)->default('warning');
            $table->string('title', 255);
            $table->text('message');
            $table->json('metric_snapshot')->nullable();
            $table->boolean('circuit_breaker_applied')->default(false);
            $table->string('delivery_channel', 24)->default('dingtalk');
            $table->string('delivery_mode', 16)->default('mock');
            $table->string('webhook_target_masked', 255)->nullable();
            $table->string('delivery_status', 16)->default('pending');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->json('response_receipt')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('triggered_at');
            $table->timestamp('sent_at')->nullable();
            $table->string('seed_key', 128)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'seed_key'], 'alert_logs_tenant_seed_key_unique');
            $table->index(['tenant_id', 'metric_type', 'triggered_at'], 'alert_logs_tenant_metric_triggered_idx');
            $table->index(['tenant_id', 'delivery_status', 'triggered_at'], 'alert_logs_tenant_status_triggered_idx');
            $table->index(['tenant_id', 'ad_account_id'], 'alert_logs_tenant_account_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_logs');
    }
};
