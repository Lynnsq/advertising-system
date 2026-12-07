<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dss_line_items', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained('ad_accounts');
            $table->foreignId('campaign_id')->constrained('ad_campaigns');
            $table->string('external_id', 128);
            $table->string('name', 255);
            $table->string('billing_model', 16)->default('cpm');
            $table->decimal('cpm_bid', 12, 4);
            $table->decimal('budget', 14, 2);
            $table->json('audience_segments')->nullable();
            $table->json('placement_slots')->nullable();
            $table->foreignId('creative_id')->nullable()->constrained('ad_creatives')->nullOnDelete();
            $table->string('status', 24)->default('enabled');
            $table->string('sync_state', 24)->default('synced');
            $table->string('sync_error', 500)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('external_updated_at')->nullable();
            $table->json('extra_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['ad_account_id', 'external_id'], 'dss_line_items_account_external_unique');
            $table->index(['tenant_id', 'ad_account_id', 'campaign_id', 'status'], 'dss_line_items_tenant_account_campaign_status_idx');
            $table->index(['tenant_id', 'creative_id'], 'dss_line_items_tenant_creative_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dss_line_items');
    }
};
