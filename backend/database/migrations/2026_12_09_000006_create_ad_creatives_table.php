<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_creatives', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained('ad_accounts')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('ad_campaigns')->nullOnDelete();
            $table->string('creative_type', 24);
            $table->string('name', 180);
            $table->string('headline', 255)->nullable();
            $table->string('brand_name', 120)->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->string('media_url', 500)->nullable();
            $table->json('media_meta')->nullable();
            $table->string('click_url', 500)->nullable();
            $table->string('review_status', 24)->default('draft');
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('seed_key', 128)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'seed_key'], 'ad_creatives_tenant_seed_key_unique');
            $table->index(['tenant_id', 'ad_account_id', 'review_status'], 'ad_creatives_tenant_account_review_idx');
            $table->index(['tenant_id', 'campaign_id'], 'ad_creatives_tenant_campaign_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_creatives');
    }
};
