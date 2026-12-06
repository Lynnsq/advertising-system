<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_placement_daily_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('ad_accounts');
            $table->foreignId('campaign_id')->constrained('ad_campaigns');
            $table->date('metric_date');
            $table->string('placement_type', 32);
            $table->string('device_type', 16);
            $table->char('currency', 3);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->decimal('spend', 14, 2)->default(0);
            $table->decimal('advertised_sales_3d', 14, 2)->default(0);
            $table->decimal('other_sales_3d', 14, 2)->default(0);
            $table->decimal('sales_3d', 14, 2)->default(0);
            $table->unsignedInteger('orders_3d')->default(0);
            $table->decimal('advertised_sales_14d', 14, 2)->default(0);
            $table->decimal('other_sales_14d', 14, 2)->default(0);
            $table->decimal('sales_14d', 14, 2)->default(0);
            $table->unsignedInteger('orders_14d')->default(0);
            $table->decimal('advertised_sales_30d', 14, 2)->default(0);
            $table->decimal('other_sales_30d', 14, 2)->default(0);
            $table->decimal('sales_30d', 14, 2)->default(0);
            $table->unsignedInteger('orders_30d')->default(0);
            $table->timestamps();

            $table->unique(
                ['account_id', 'campaign_id', 'metric_date', 'placement_type', 'device_type'],
                'ad_placement_daily_metrics_unique',
            );
            $table->index(
                ['tenant_id', 'account_id', 'metric_date'],
                'ad_placement_daily_metrics_tenant_account_date_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_placement_daily_metrics');
    }
};
