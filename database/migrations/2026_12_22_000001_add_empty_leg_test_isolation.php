<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_test_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->string('reason', 500);
            $table->timestampsTz();
            $table->index(['active', 'user_id']);
        });

        Schema::create('empty_leg_test_providers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('provider_id')->unique()->constrained('providers')->restrictOnDelete();
            $table->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->string('reason', 500);
            $table->timestampsTz();
            $table->index(['active', 'provider_id']);
        });

        // Existing rows remain LIVE (false). TEST identity propagates through
        // aircraft -> Empty Leg -> publication -> booking -> payment attempt.
        Schema::table('aircraft', function (Blueprint $table): void {
            $table->boolean('is_empty_leg_test')->default(false)->index();
        });
        Schema::table('empty_legs', function (Blueprint $table): void {
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('empty_leg_publications', function (Blueprint $table): void {
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('empty_leg_bookings', function (Blueprint $table): void {
            $table->boolean('is_test')->default(false)->index();
        });
        Schema::table('empty_leg_payment_attempts', function (Blueprint $table): void {
            // Stripe API mode and data scope are distinct. Historical livemode
            // is unreliable for attempts that never reached Stripe.
            $table->string('stripe_mode', 4)->nullable()->index();
            $table->string('financial_scope', 32)->default('legacy_unverified')->index();
        });

        if (DB::getDriverName() === 'pgsql') {
            // Composite foreign keys make the server-derived scope agree at
            // every link in the resource chain, in addition to app checks.
            DB::statement('CREATE UNIQUE INDEX aircraft_scope_identity_uq ON aircraft (id, provider_id, is_empty_leg_test)');
            DB::statement('CREATE UNIQUE INDEX empty_legs_scope_identity_uq ON empty_legs (id, is_test)');
            DB::statement('CREATE UNIQUE INDEX empty_leg_publications_scope_identity_uq ON empty_leg_publications (id, is_test)');
            DB::statement('ALTER TABLE empty_legs ADD CONSTRAINT empty_legs_aircraft_scope_fk FOREIGN KEY (aircraft_id, provider_id, is_test) REFERENCES aircraft (id, provider_id, is_empty_leg_test)');
            DB::statement('ALTER TABLE empty_leg_publications ADD CONSTRAINT empty_leg_publication_scope_fk FOREIGN KEY (empty_leg_id, is_test) REFERENCES empty_legs (id, is_test)');
            DB::statement('ALTER TABLE empty_leg_bookings ADD CONSTRAINT empty_leg_booking_scope_fk FOREIGN KEY (publication_id, is_test) REFERENCES empty_leg_publications (id, is_test)');
            DB::statement("ALTER TABLE empty_leg_payment_attempts ADD CONSTRAINT empty_leg_payment_scope_valid CHECK (financial_scope IN ('live', 'test', 'legacy_unverified') AND (stripe_mode IS NULL OR stripe_mode IN ('live', 'test'))) ");
        }

        // Historical attempts retain their monetary/status fields. Their
        // scope is explicitly unverified until reconciled from trustworthy
        // Stripe evidence; no financial/contractual side effect may rely on it.
    }

    public function down(): void
    {
        // Avoid a lossy rollback after synthetic resources or classified
        // attempts have been written. Back up/export and use an explicit
        // operator-led archival procedure before reversing such a deployment.
        if (Schema::hasTable('empty_leg_test_accounts')
            && (DB::table('empty_leg_test_accounts')->exists() || DB::table('empty_leg_test_providers')->exists()
                || DB::table('empty_leg_bookings')->where('is_test', true)->exists()
                || DB::table('empty_leg_payment_attempts')->whereNotNull('stripe_mode')->exists())) {
            throw new RuntimeException('Refusing to roll back Empty Legs TEST isolation while authorization, test bookings, or classified attempts exist.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE empty_leg_payment_attempts DROP CONSTRAINT IF EXISTS empty_leg_payment_scope_valid');
            DB::statement('ALTER TABLE empty_leg_bookings DROP CONSTRAINT IF EXISTS empty_leg_booking_scope_fk');
            DB::statement('ALTER TABLE empty_leg_publications DROP CONSTRAINT IF EXISTS empty_leg_publication_scope_fk');
            DB::statement('ALTER TABLE empty_legs DROP CONSTRAINT IF EXISTS empty_legs_aircraft_scope_fk');
            DB::statement('DROP INDEX IF EXISTS empty_leg_publications_scope_identity_uq');
            DB::statement('DROP INDEX IF EXISTS empty_legs_scope_identity_uq');
            DB::statement('DROP INDEX IF EXISTS aircraft_scope_identity_uq');
        }
        Schema::table('empty_leg_payment_attempts', fn (Blueprint $table) => $table->dropColumn('stripe_mode'));
        Schema::table('empty_leg_payment_attempts', fn (Blueprint $table) => $table->dropColumn('financial_scope'));
        Schema::table('empty_leg_bookings', fn (Blueprint $table) => $table->dropColumn('is_test'));
        Schema::table('empty_leg_publications', fn (Blueprint $table) => $table->dropColumn('is_test'));
        Schema::table('empty_legs', fn (Blueprint $table) => $table->dropColumn('is_test'));
        Schema::table('aircraft', fn (Blueprint $table) => $table->dropColumn('is_empty_leg_test'));
        Schema::dropIfExists('empty_leg_test_providers');
        Schema::dropIfExists('empty_leg_test_accounts');
    }
};
