<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dayparting_schedules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained('ad_accounts')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('ad_campaigns')->cascadeOnDelete();
            $table->string('name', 180)->nullable();
            $table->string('timezone', 64)->default('America/Los_Angeles');
            $table->string('mode', 24)->default('bid_multiplier');
            $table->json('hourly_matrix');
            $table->decimal('base_daily_budget', 14, 2)->nullable();
            $table->json('base_bid_snapshot')->nullable();
            $table->decimal('last_applied_multiplier', 12, 4)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->string('last_applied_hour', 64)->nullable();
            $table->timestamp('last_applied_at')->nullable();
            $table->string('seed_key', 128)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'seed_key'], 'dayparting_schedules_tenant_seed_key_unique');
            $table->unique(['tenant_id', 'campaign_id', 'mode'], 'dayparting_schedules_tenant_campaign_mode_unique');
            $table->index(['tenant_id', 'ad_account_id', 'is_enabled'], 'dayparting_schedules_tenant_account_enabled_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dayparting_schedules');
    }
};
