<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_legs', function (Blueprint $table): void {
            $table->timestampTz('deleted_at')->nullable()->index();
        });

        Schema::table('empty_leg_publications', function (Blueprint $table): void {
            $table->timestampTz('archived_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        // Intentionally non-destructive: archive/deletion markers must survive rollback.
    }
};
