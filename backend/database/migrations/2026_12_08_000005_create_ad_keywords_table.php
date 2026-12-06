<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_keywords', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained('ad_accounts');
            $table->foreignId('campaign_id')->constrained('ad_campaigns');
            $table->foreignId('ad_group_id')->constrained('ad_groups');
            $table->string('external_id', 128);
            $table->string('keyword_text', 255);
            $table->string('match_type', 24);
            $table->decimal('bid', 12, 4);
            $table->string('status', 24)->default('enabled');
            $table->string('sync_state', 24)->default('synced');
            $table->string('sync_error', 500)->nullable();
            $table->json('extra_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['ad_account_id', 'external_id'], 'ad_keywords_account_external_unique');
            $table->index(['tenant_id', 'ad_group_id', 'match_type', 'status'], 'ad_keywords_tenant_group_match_status_idx');
            $table->index(['tenant_id', 'ad_account_id', 'keyword_text'], 'ad_keywords_tenant_account_text_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_keywords');
    }
};
