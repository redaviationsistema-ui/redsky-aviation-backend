<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('aircraft') || Schema::hasColumn('aircraft', 'test_source_aircraft_id')) {
            return;
        }

        Schema::table('aircraft', function (Blueprint $table): void {
            // Nullable to preserve older synthetic inventory created from safe templates.
            // The source is validated against provider_id by the generator; deliberately
            // avoid a FK that would block deletion of a commercial aircraft.
            $table->unsignedBigInteger('test_source_aircraft_id')->nullable();
            $table->index(['provider_id', 'test_source_aircraft_id'], 'aircraft_test_source_lookup_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('aircraft') || ! Schema::hasColumn('aircraft', 'test_source_aircraft_id')) {
            return;
        }

        Schema::table('aircraft', function (Blueprint $table): void {
            $table->dropIndex('aircraft_test_source_lookup_idx');
            $table->dropColumn('test_source_aircraft_id');
        });
    }
};
