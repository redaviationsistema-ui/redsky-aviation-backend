<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_leg_contract_templates', function (Blueprint $table): void {
            $table->char('company_snapshot_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Empty Legs company identity approval history is forward-only.');
    }
};
