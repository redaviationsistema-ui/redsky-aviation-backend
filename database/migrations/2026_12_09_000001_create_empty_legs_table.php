<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_legs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('providers')->restrictOnDelete();
            $table->foreignId('aircraft_id')->constrained('aircraft')->restrictOnDelete();
            $table->foreignId('origin_airport_id')->constrained('airports')->restrictOnDelete();
            $table->foreignId('destination_airport_id')->constrained('airports')->restrictOnDelete();
            $table->timestampTz('departure_at');
            $table->timestampTz('arrival_at');
            $table->timestampsTz();

            $table->index(['aircraft_id', 'departure_at']);
            $table->index(['provider_id', 'id']);
            $table->index(['origin_airport_id', 'destination_airport_id', 'departure_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empty_legs');
    }
};
