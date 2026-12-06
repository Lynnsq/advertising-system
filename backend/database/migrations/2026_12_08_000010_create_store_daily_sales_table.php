<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_daily_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->date('metric_date');
            $table->char('currency', 3);
            $table->decimal('total_sales', 14, 2)->default(0);
            $table->unsignedInteger('total_orders')->default(0);
            $table->decimal('organic_sales', 14, 2)->default(0);
            $table->timestamps();

            $table->unique(['store_id', 'metric_date'], 'store_daily_sales_store_date_unique');
            $table->index(['tenant_id', 'metric_date'], 'store_daily_sales_tenant_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_daily_sales');
    }
};
