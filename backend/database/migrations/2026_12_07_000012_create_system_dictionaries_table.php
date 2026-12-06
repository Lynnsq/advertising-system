<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_dictionaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $table->string('group_code', 64);
            $table->string('item_key', 64);
            $table->string('label_zh', 128);
            $table->string('label_en', 128);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->json('extra')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'group_code', 'item_key'], 'system_dictionaries_tenant_group_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_dictionaries');
    }
};
