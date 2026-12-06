<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained('ad_accounts');
            $table->foreignId('campaign_id')->constrained('ad_campaigns');
            $table->foreignId('ad_group_id')->constrained('ad_groups');
            $table->foreignId('catalog_product_id')->nullable()->constrained('catalog_products')->nullOnDelete();
            $table->string('external_id', 128);
            $table->string('item_id', 64);
            $table->string('sku', 64);
            $table->string('title', 255);
            $table->decimal('bid', 12, 4)->nullable();
            $table->string('status', 24)->default('enabled');
            $table->boolean('paused_by_guard')->default(false);
            $table->string('sync_state', 24)->default('synced');
            $table->string('sync_error', 500)->nullable();
            $table->json('extra_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['ad_account_id', 'external_id'], 'ad_items_account_external_unique');
            $table->index(['tenant_id', 'ad_group_id', 'status'], 'ad_items_tenant_group_status_idx');
            $table->index(['tenant_id', 'catalog_product_id'], 'ad_items_tenant_catalog_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_items');
    }
};
