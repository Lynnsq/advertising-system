<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_search_term_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('ad_accounts');
            $table->foreignId('campaign_id')->constrained('ad_campaigns');
            $table->foreignId('ad_group_id')->constrained('ad_groups');
            $table->date('metric_date');
            $table->string('search_term', 255);
            $table->string('source_type', 16);
            $table->foreignId('source_keyword_id')->nullable()->constrained('ad_keywords')->nullOnDelete();
            $table->char('currency', 3);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->decimal('spend', 14, 2)->default(0);
            $table->decimal('sales_3d', 14, 2)->default(0);
            $table->unsignedInteger('orders_3d')->default(0);
            $table->decimal('sales_14d', 14, 2)->default(0);
            $table->unsignedInteger('orders_14d')->default(0);
            $table->decimal('sales_30d', 14, 2)->default(0);
            $table->unsignedInteger('orders_30d')->default(0);
            $table->string('harvested_status', 24)->default('none');
            $table->timestamps();

            $table->unique(
                ['account_id', 'ad_group_id', 'metric_date', 'search_term', 'source_type'],
                'ad_search_term_metrics_unique',
            );
            $table->index(
                ['tenant_id', 'account_id', 'metric_date'],
                'ad_search_term_metrics_tenant_account_date_idx',
            );
            $table->index(
                ['tenant_id', 'ad_group_id', 'search_term'],
                'ad_search_term_metrics_tenant_group_term_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_search_term_metrics');
    }
};
