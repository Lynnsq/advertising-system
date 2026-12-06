<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('platform_id')->constrained('ad_platforms');
            $table->foreignId('ad_account_id')->constrained('ad_accounts');
            $table->string('external_id', 128);
            $table->string('name', 255);
            $table->string('campaign_type', 32);
            $table->string('targeting_type', 24);
            $table->string('status', 24)->default('enabled');
            $table->decimal('daily_budget', 14, 2);
            $table->decimal('total_budget', 14, 2)->nullable();
            $table->boolean('budget_rollover')->default(false);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('sync_state', 24)->default('synced');
            $table->string('sync_error', 500)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('external_updated_at')->nullable();
            $table->json('extra_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['ad_account_id', 'external_id'], 'ad_campaigns_account_external_unique');
            $table->index(['tenant_id', 'ad_account_id', 'status', 'campaign_type'], 'ad_campaigns_tenant_account_status_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_campaigns');
    }
};
