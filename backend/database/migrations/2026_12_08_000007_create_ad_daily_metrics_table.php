<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_daily_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('platform_id')->constrained('ad_platforms');
            $table->foreignId('account_id')->constrained('ad_accounts');
            $table->date('metric_date');
            $table->string('entity_type', 24);
            $table->unsignedBigInteger('entity_id');
            $table->char('currency', 3);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->decimal('spend', 14, 2)->default(0);
            $table->decimal('advertised_sales_3d', 14, 2)->default(0);
            $table->decimal('other_sales_3d', 14, 2)->default(0);
            $table->decimal('sales_3d', 14, 2)->default(0);
            $table->unsignedInteger('orders_3d')->default(0);
            $table->unsignedInteger('units_3d')->default(0);
            $table->decimal('advertised_sales_14d', 14, 2)->default(0);
            $table->decimal('other_sales_14d', 14, 2)->default(0);
            $table->decimal('sales_14d', 14, 2)->default(0);
            $table->unsignedInteger('orders_14d')->default(0);
            $table->unsignedInteger('units_14d')->default(0);
            $table->decimal('advertised_sales_30d', 14, 2)->default(0);
            $table->decimal('other_sales_30d', 14, 2)->default(0);
            $table->decimal('sales_30d', 14, 2)->default(0);
            $table->unsignedInteger('orders_30d')->default(0);
            $table->unsignedInteger('units_30d')->default(0);
            $table->timestamps();

            $table->index(['account_id', 'metric_date', 'entity_type'], 'ad_daily_metrics_account_date_entity_type_idx');
            $table->unique(['account_id', 'metric_date', 'entity_type', 'entity_id'], 'ad_daily_metrics_account_date_entity_unique');
            $table->index(['tenant_id', 'metric_date', 'entity_type'], 'ad_daily_metrics_tenant_date_entity_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_daily_metrics');
    }
};
