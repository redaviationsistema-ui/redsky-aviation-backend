<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_bookings', function (Blueprint $table) {
            $table->id();
            $table->uuid('folio')->unique();
            $table->foreignId('publication_id')->constrained('empty_leg_publications')->restrictOnDelete();
            $table->foreignId('client_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->string('status', 20)->default('held');
            $table->unsignedBigInteger('unit_price_minor');
            $table->char('currency', 3);
            $table->unsignedBigInteger('total_minor');
            $table->unsignedSmallInteger('deposit_percent');
            $table->unsignedBigInteger('deposit_minor');
            $table->unsignedBigInteger('balance_minor');
            $table->timestampTz('expires_at');
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestampsTz();
            $table->index(['publication_id', 'status', 'expires_at'], 'empty_leg_bookings_inventory_idx');
            $table->index(['client_id', 'id']);
            $table->index(['status', 'expires_at', 'id']);
            $table->index('created_at');
        });

        Schema::create('empty_leg_passengers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('empty_leg_bookings')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->text('full_name');
            $table->timestampsTz();
            $table->unique(['booking_id', 'position']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE empty_leg_bookings ADD CONSTRAINT empty_leg_booking_values CHECK (
                    quantity > 0 AND status IN ('held','expired','cancelled','confirmed','completed')
                    AND currency IN ('MXN','USD') AND unit_price_minor > 0 AND total_minor > 0
                    AND total_minor::numeric = unit_price_minor::numeric * quantity
                    AND deposit_percent BETWEEN 0 AND 100 AND deposit_minor >= 0 AND balance_minor >= 0
                    AND deposit_minor::numeric = floor((total_minor::numeric * deposit_percent + 50) / 100)
                    AND total_minor::numeric = deposit_minor::numeric + balance_minor
                )
                SQL);
            DB::statement('ALTER TABLE empty_leg_passengers ADD CONSTRAINT empty_leg_passenger_position CHECK (position > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('empty_leg_passengers');
        Schema::dropIfExists('empty_leg_bookings');
    }
};
