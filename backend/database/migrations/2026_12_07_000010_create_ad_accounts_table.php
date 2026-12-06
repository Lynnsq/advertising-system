<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('platform_id')->constrained('ad_platforms');
            $table->foreignId('store_id')->constrained('stores');
            $table->foreignId('credential_id')->nullable()->constrained('platform_credentials')->nullOnDelete();
            $table->string('external_id', 128);
            $table->string('name', 128);
            $table->string('account_type', 24);
            $table->string('brand', 128)->nullable();
            $table->string('product_line', 128)->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('marketplace', 16);
            $table->char('currency', 3)->default('USD');
            $table->string('timezone', 64)->default('America/Los_Angeles');
            $table->string('status', 20)->default('active');
            $table->string('sync_status', 20)->default('idle');
            $table->timestamp('last_synced_at')->nullable();
            $table->json('extra_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'platform_id', 'external_id'], 'ad_accounts_tenant_platform_external_unique');
            $table->index(['tenant_id', 'account_type', 'brand', 'owner_user_id'], 'ad_accounts_tenant_type_brand_owner_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_accounts');
    }
};
