<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empty_leg_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('draft');
            $table->unsignedSmallInteger('offered_seats');
            $table->unsignedBigInteger('price_per_seat_minor');
            $table->char('currency', 3);
            $table->unsignedSmallInteger('deposit_percent')->default(50);
            $table->timestampTz('booking_deadline_at');
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestampsTz();

            $table->index(['status', 'booking_deadline_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empty_leg_publications');
    }
};
