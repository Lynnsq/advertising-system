<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('item_id', 64);
            $table->string('sku', 64);
            $table->string('title', 255);
            $table->string('brand', 128)->nullable();
            $table->string('product_line', 128)->nullable();
            $table->string('category_name', 128)->nullable();
            $table->string('image_url', 512)->nullable();
            $table->decimal('price', 14, 2);
            $table->integer('inventory_qty')->default(0);
            $table->string('stock_status', 24)->default('in_stock');
            $table->boolean('has_buy_box')->default(true);
            $table->decimal('buy_box_price', 14, 2)->nullable();
            $table->integer('organic_rank')->nullable();
            $table->boolean('category_match')->default(true);
            $table->decimal('rating', 3, 2)->default(0);
            $table->integer('review_count')->default(0);
            $table->unsignedTinyInteger('listing_score')->default(0);
            $table->boolean('retail_ready')->default(false);
            $table->boolean('auto_pause_on_stockout')->default(true);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'store_id', 'item_id'], 'catalog_products_tenant_store_item_unique');
            $table->index(['tenant_id', 'sku'], 'catalog_products_tenant_sku_idx');
            $table->index(['tenant_id', 'has_buy_box', 'stock_status'], 'catalog_products_tenant_buybox_stock_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_products');
    }
};
