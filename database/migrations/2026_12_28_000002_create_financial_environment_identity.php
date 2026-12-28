<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('financial_environment_identity')) {
            Schema::create('financial_environment_identity', function (Blueprint $table): void {
                $table->unsignedSmallInteger('singleton')->primary();
                $table->string('environment', 16);
                $table->string('isolation_marker', 255);
                $table->timestampsTz();
            });
        }

        $environment = strtolower(trim((string) config('financial_environment.environment')));
        $marker = trim((string) config('financial_environment.demo_isolation_marker'));
        if ($environment === 'demo' && $marker !== ''
            && ! DB::table('financial_environment_identity')->where('singleton', 1)->exists()) {
            DB::table('financial_environment_identity')->insert([
                'singleton' => 1, 'environment' => 'demo', 'isolation_marker' => $marker,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only to preserve the DEMO database isolation identity.');
    }
};
