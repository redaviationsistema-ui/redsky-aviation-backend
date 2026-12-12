<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_operational_completions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empty_leg_id')->unique();
            $table->unsignedBigInteger('completed_by_user_id');
            $table->text('completion_note');
            $table->timestampTz('completed_at');
            $table->timestampsTz();
        });

        Schema::create('empty_leg_reschedule_proposals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('booking_id')->index();
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestampTz('original_departure_at');
            $table->timestampTz('original_arrival_at');
            $table->timestampTz('proposed_departure_at');
            $table->timestampTz('proposed_arrival_at');
            $table->string('reason', 1000);
            $table->string('status', 20)->default('proposed');
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->index(['booking_id', 'status', 'id'], 'empty_leg_reschedule_booking_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empty_leg_reschedule_proposals');
        Schema::dropIfExists('empty_leg_operational_completions');
    }
};
