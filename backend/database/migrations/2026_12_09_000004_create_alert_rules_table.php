<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_rules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->nullable()->constrained('ad_accounts')->nullOnDelete();
            $table->string('name', 180);
            $table->string('metric_type', 24);
            $table->string('severity', 16)->default('warning');
            $table->decimal('threshold_value', 12, 4);
            $table->unsignedSmallInteger('comparison_window_hours')->default(24);
            $table->boolean('auto_circuit_break')->default(false);
            $table->string('channel', 24)->default('dingtalk');
            $table->string('delivery_mode', 16)->default('mock');
            $table->text('webhook_url_encrypted')->nullable();
            $table->text('webhook_secret_encrypted')->nullable();
            $table->unsignedSmallInteger('cooldown_minutes')->default(60);
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('last_triggered_at')->nullable();
            $table->json('extra_config')->nullable();
            $table->string('seed_key', 128)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'seed_key'], 'alert_rules_tenant_seed_key_unique');
            $table->index(['tenant_id', 'metric_type', 'is_enabled'], 'alert_rules_tenant_metric_enabled_idx');
            $table->index(['tenant_id', 'ad_account_id'], 'alert_rules_tenant_account_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_rules');
    }
};
