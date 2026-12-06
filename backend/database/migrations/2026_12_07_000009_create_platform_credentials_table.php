<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('platform_id')->constrained('ad_platforms');
            $table->string('name', 128);
            $table->string('auth_type', 32)->default('oauth2');
            $table->text('credentials_encrypted');
            $table->string('status', 20)->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'platform_id', 'status'], 'platform_credentials_tenant_platform_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_credentials');
    }
};
