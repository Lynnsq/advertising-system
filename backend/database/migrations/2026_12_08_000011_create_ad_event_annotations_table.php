<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_event_annotations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('ad_accounts')->cascadeOnDelete();
            $table->string('entity_type', 24);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->date('event_date');
            $table->timestamp('event_at');
            $table->string('event_type', 32);
            $table->string('title', 255);
            $table->json('detail')->nullable();
            $table->string('actor_name', 128);
            $table->string('seed_key', 128)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'seed_key'], 'ad_event_annotations_tenant_seed_key_unique');
            $table->index(['tenant_id', 'account_id', 'event_date'], 'ad_event_annotations_tenant_account_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_event_annotations');
    }
};
