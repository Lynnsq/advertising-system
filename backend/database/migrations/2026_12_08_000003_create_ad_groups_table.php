<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained('ad_accounts');
            $table->foreignId('campaign_id')->constrained('ad_campaigns');
            $table->string('external_id', 128);
            $table->string('name', 255);
            $table->string('status', 24)->default('enabled');
            $table->decimal('default_bid', 12, 4);
            $table->string('sync_state', 24)->default('synced');
            $table->string('sync_error', 500)->nullable();
            $table->json('extra_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['ad_account_id', 'external_id'], 'ad_groups_account_external_unique');
            $table->index(['tenant_id', 'campaign_id', 'status'], 'ad_groups_tenant_campaign_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_groups');
    }
};
