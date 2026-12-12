<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_event_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->string('event_type', 120);
            $table->string('aggregate_type', 80);
            $table->unsignedBigInteger('aggregate_id');
            $table->string('idempotency_key', 220)->unique();
            $table->json('payload')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('occurred_at');
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'available_at', 'id'], 'empty_leg_outbox_pending_idx');
            $table->index(['aggregate_type', 'aggregate_id', 'occurred_at'], 'empty_leg_outbox_aggregate_idx');
        });

        Schema::create('empty_leg_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid');
            $table->unsignedBigInteger('recipient_user_id');
            $table->string('channel', 20);
            $table->string('device_uuid', 128)->nullable();
            $table->string('delivery_key', 220)->unique();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->string('last_error_code', 100)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'available_at', 'id'], 'empty_leg_delivery_pending_idx');
            $table->index(['event_uuid', 'recipient_user_id', 'channel'], 'empty_leg_delivery_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empty_leg_notification_deliveries');
        Schema::dropIfExists('empty_leg_event_outbox');
    }
};
