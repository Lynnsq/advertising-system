<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_permission_scopes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->string('scope_mode', 16)->default('all');
            $table->json('platform_ids')->nullable();
            $table->json('store_ids')->nullable();
            $table->json('ad_account_ids')->nullable();
            $table->json('sku_list')->nullable();
            $table->json('campaign_ids')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'subject_type', 'subject_id'], 'data_scopes_tenant_subject_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_permission_scopes');
    }
};
