<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_legs', function (Blueprint $table): void {
            $table->string('origin_timezone', 100)->nullable();
            $table->string('destination_timezone', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empty_legs', function (Blueprint $table): void {
            $table->dropColumn(['origin_timezone', 'destination_timezone']);
        });
    }
};
