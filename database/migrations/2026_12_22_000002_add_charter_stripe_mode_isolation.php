<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charter_test_payment_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->boolean('active')->default(true)->index();
            $table->string('reason', 500);
            $table->timestampTz('authorized_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });

        Schema::table('reservations', function (Blueprint $table) {
            // This marks only synthetic reservations. It does not classify Stripe history.
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('flight_requests', function (Blueprint $table) {
            // Server-managed marker required to keep TEST reservations synthetic end-to-end.
            $table->boolean('is_test')->default(false)->index();
            $table->char('fixture_fingerprint', 64)->nullable()->index();
        });
        Schema::table('providers', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('aircraft', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('quotes', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('reservation_contracts', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('charter_payment_operations', function (Blueprint $table) {
            $table->string('stripe_mode', 4)->nullable()->index();
            $table->boolean('livemode')->nullable();
            $table->foreignId('test_authorization_id')->nullable()
                ->constrained('charter_test_payment_authorizations')->restrictOnDelete();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->string('stripe_mode', 4)->nullable()->index();
            $table->boolean('livemode')->nullable();
        });
        Schema::table('charter_refunds', function (Blueprint $table) {
            $table->string('stripe_mode', 4)->nullable()->index();
            $table->boolean('livemode')->nullable();
        });
        Schema::table('charter_payment_exceptions', function (Blueprint $table) {
            $table->string('stripe_mode', 4)->nullable()->index();
            $table->boolean('livemode')->nullable();
        });
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->string('stripe_mode', 4)->nullable()->index();
            $table->string('product_scope', 40)->nullable()->index();
            $table->string('outcome_code', 80)->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE charter_payment_operations ADD CONSTRAINT charter_payment_mode_pair_ck CHECK ((stripe_mode IS NULL AND livemode IS NULL) OR (stripe_mode = 'test' AND livemode = FALSE) OR (stripe_mode = 'live' AND livemode = TRUE))");
            DB::statement("ALTER TABLE charter_payment_operations ADD CONSTRAINT charter_payment_test_auth_ck CHECK ((stripe_mode IS NULL AND test_authorization_id IS NULL) OR (stripe_mode = 'test' AND test_authorization_id IS NOT NULL) OR (stripe_mode = 'live' AND test_authorization_id IS NULL))");
            DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_stripe_mode_pair_ck CHECK ((stripe_mode IS NULL AND livemode IS NULL) OR (stripe_mode = 'test' AND livemode = FALSE) OR (stripe_mode = 'live' AND livemode = TRUE))");
            DB::statement("ALTER TABLE charter_refunds ADD CONSTRAINT charter_refunds_mode_pair_ck CHECK ((stripe_mode IS NULL AND livemode IS NULL) OR (stripe_mode = 'test' AND livemode = FALSE) OR (stripe_mode = 'live' AND livemode = TRUE))");
            DB::statement("ALTER TABLE charter_payment_exceptions ADD CONSTRAINT charter_payment_exceptions_mode_pair_ck CHECK ((stripe_mode IS NULL AND livemode IS NULL) OR (stripe_mode = 'test' AND livemode = FALSE) OR (stripe_mode = 'live' AND livemode = TRUE))");
            DB::statement("ALTER TABLE charter_payment_operations ADD CONSTRAINT charter_payment_stripe_mode_ck CHECK (stripe_mode IS NULL OR stripe_mode IN ('test', 'live'))");
            DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_stripe_mode_ck CHECK (stripe_mode IS NULL OR stripe_mode IN ('test', 'live'))");
            DB::statement("ALTER TABLE charter_refunds ADD CONSTRAINT charter_refunds_stripe_mode_ck CHECK (stripe_mode IS NULL OR stripe_mode IN ('test', 'live'))");
            DB::statement("ALTER TABLE charter_payment_exceptions ADD CONSTRAINT charter_payment_exceptions_stripe_mode_ck CHECK (stripe_mode IS NULL OR stripe_mode IN ('test', 'live'))");
            DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_stripe_mode_ck CHECK (stripe_mode IS NULL OR stripe_mode IN ('test', 'live'))");
            DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_product_scope_ck CHECK (product_scope IS NULL OR product_scope IN ('charter', 'empty_legs', 'billing', 'review'))");
            // Historical rows remain NULL. These indexes constrain only newly scoped references.
            DB::statement("CREATE UNIQUE INDEX charter_payment_ops_scoped_pi_uq ON charter_payment_operations (stripe_mode, stripe_payment_intent_id) WHERE stripe_mode IS NOT NULL AND stripe_payment_intent_id IS NOT NULL");
            DB::statement("CREATE UNIQUE INDEX charter_payment_ops_scoped_checkout_uq ON charter_payment_operations (stripe_mode, stripe_checkout_session_id) WHERE stripe_mode IS NOT NULL AND stripe_checkout_session_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Charter Stripe scope is financial history and this migration is forward-only.');
    }
};
