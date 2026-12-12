<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_leg_refunds', function (Blueprint $table) {
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestampTz('next_retry_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This financial migration is forward-only to preserve refund retry history.');
    }
};
