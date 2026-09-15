<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('access_payments')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS access_payments_provider_invoice_id_unique_not_null ON access_payments (provider_invoice_id) WHERE provider_invoice_id IS NOT NULL');
            DB::statement('CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS access_payments_provider_checkout_id_unique_not_null ON access_payments (provider_checkout_id) WHERE provider_checkout_id IS NOT NULL');

            return;
        }

        Schema::table('access_payments', function ($table) {
            $table->unique('provider_invoice_id', 'access_payments_provider_invoice_id_unique_not_null');
            $table->unique('provider_checkout_id', 'access_payments_provider_checkout_id_unique_not_null');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS access_payments_provider_invoice_id_unique_not_null');
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS access_payments_provider_checkout_id_unique_not_null');

            return;
        }

        if (! Schema::hasTable('access_payments')) {
            return;
        }

        Schema::table('access_payments', function ($table) {
            $table->dropUnique('access_payments_provider_invoice_id_unique_not_null');
            $table->dropUnique('access_payments_provider_checkout_id_unique_not_null');
        });
    }
};
