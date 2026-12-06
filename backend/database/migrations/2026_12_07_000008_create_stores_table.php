<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('platform_id')->constrained('ad_platforms');
            $table->string('code', 64);
            $table->string('name', 128);
            $table->string('marketplace', 16);
            $table->string('seller_type', 24);
            $table->string('seller_id', 128)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->string('timezone', 64)->default('America/Los_Angeles');
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'platform_id', 'code'], 'stores_tenant_platform_code_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stores');
    }
};
