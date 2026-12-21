<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_leg_contract_documents', function (Blueprint $table): void {
            $table->char('snapshot_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Empty Legs document snapshot integrity history is forward-only.');
    }
};
