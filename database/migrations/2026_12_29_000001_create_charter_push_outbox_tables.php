<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charter_notification_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->uuid('transition_uuid')->unique();
            $table->string('event_type', 120);
            $table->unsignedBigInteger('flight_request_id');
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 220)->unique();
            $table->json('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('occurred_at');
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->string('last_error_code', 100)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'available_at', 'id'], 'charter_outbox_pending_idx');
            $table->index(['flight_request_id', 'event_type', 'occurred_at'], 'charter_outbox_request_idx');
        });

        Schema::create('charter_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outbox_event_id')->constrained('charter_notification_outbox')->cascadeOnDelete();
            $table->string('device_uuid', 128);
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->string('last_error_code', 100)->nullable();
            $table->timestampsTz();
            $table->unique(['outbox_event_id', 'device_uuid'], 'charter_delivery_event_device_uq');
            $table->index(['status', 'available_at', 'id'], 'charter_delivery_pending_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charter_notification_deliveries');
        Schema::dropIfExists('charter_notification_outbox');
    }
};
