<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Historical TEST operations may retain an individual authorization ID,
        // while new Render-gated TEST operations intentionally have no per-user row.
        DB::statement('ALTER TABLE charter_payment_operations DROP CONSTRAINT IF EXISTS charter_payment_test_auth_ck');
        DB::statement("ALTER TABLE charter_payment_operations ADD CONSTRAINT charter_payment_test_auth_ck CHECK ((stripe_mode IS NULL AND test_authorization_id IS NULL) OR (stripe_mode = 'test') OR (stripe_mode = 'live' AND test_authorization_id IS NULL))");
    }

    public function down(): void
    {
        throw new RuntimeException('Charter Stripe authorization history is forward-only.');
    }
};
