<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_leg_bookings', function (Blueprint $table) {
            $table->unsignedBigInteger('paid_minor')->default(0);
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->string('financial_status', 24)->default('unpaid');
            $table->timestampTz('balance_due_at')->nullable();
            $table->index(['financial_status', 'balance_due_at'], 'empty_leg_bookings_financial_due_idx');
        });

        Schema::create('empty_leg_payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('booking_id')->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->string('purpose', 16);
            $table->string('status', 24)->default('creating');
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_requested_minor');
            $table->unsignedBigInteger('amount_received_minor')->default(0);
            $table->char('amount_received_currency', 3)->nullable();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->char('idempotency_key_hash', 64);
            $table->char('request_fingerprint', 64);
            $table->string('stripe_idempotency_key', 120)->unique();
            $table->string('stripe_status', 32)->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->boolean('livemode')->default(false);
            $table->timestampTz('stripe_created_at')->nullable();
            $table->timestampTz('last_stripe_event_created_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->unique(['booking_id', 'idempotency_key_hash'], 'empty_leg_payment_booking_idem_unique');
            $table->index(['booking_id', 'id']);
            $table->index(['status', 'updated_at']);
        });

        Schema::create('empty_leg_refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('payment_attempt_id')->constrained('empty_leg_payment_attempts')->restrictOnDelete();
            $table->foreignId('booking_id')->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->string('reason', 40);
            $table->string('stripe_refund_id')->nullable()->unique();
            $table->string('stripe_idempotency_key', 120)->unique();
            $table->string('failure_code', 80)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('refunded_at')->nullable();
            $table->timestampsTz();

            $table->unique(['payment_attempt_id', 'reason'], 'empty_leg_refund_attempt_reason_unique');
            $table->index(['status', 'updated_at']);
        });

        Schema::create('empty_leg_financial_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->nullable()->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained('empty_leg_payment_attempts')->restrictOnDelete();
            $table->string('stripe_payment_intent_id')->nullable()->index();
            $table->string('exception_type', 40);
            $table->string('status', 16)->default('open');
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('code', 80);
            $table->json('details')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->unique(['payment_attempt_id', 'exception_type'], 'empty_leg_financial_exception_attempt_type_unique');
            $table->index(['status', 'exception_type']);
        });

        Schema::create('empty_leg_payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_attempt_id')->nullable()->constrained('empty_leg_payment_attempts')->restrictOnDelete();
            $table->string('stripe_event_id')->nullable()->unique();
            $table->string('stripe_event_type', 100)->nullable();
            $table->string('stripe_object_id')->nullable()->index();
            $table->string('source', 16);
            $table->string('status', 24);
            $table->string('outcome_code', 80)->nullable();
            $table->char('payload_sha256', 64)->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            $table->index(['payment_attempt_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE empty_leg_bookings ADD CONSTRAINT empty_leg_booking_financial_values_check CHECK (
                    financial_status IN ('unpaid','processing','partially_paid','paid','refund_pending','partially_refunded','refunded','review_required')
                    AND paid_minor >= 0 AND refunded_minor >= 0 AND refunded_minor <= paid_minor
                )
                SQL);
            DB::statement(<<<'SQL'
                ALTER TABLE empty_leg_payment_attempts ADD CONSTRAINT empty_leg_payment_attempt_values_check CHECK (
                    purpose IN ('deposit','balance','full')
                    AND status IN ('creating','pending','requires_action','processing','succeeded','failed','cancelled')
                    AND currency IN ('MXN','USD') AND amount_requested_minor > 0 AND amount_received_minor >= 0
                )
                SQL);
            DB::statement(<<<'SQL'
                ALTER TABLE empty_leg_refunds ADD CONSTRAINT empty_leg_refund_values_check CHECK (
                    status IN ('pending','processing','succeeded','failed') AND reason IN ('late_payment','invalid_payment')
                    AND currency IN ('MXN','USD') AND amount_minor > 0
                )
                SQL);
            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX empty_leg_payment_one_active_per_booking_unique
                ON empty_leg_payment_attempts (booking_id)
                WHERE status IN ('creating','pending','requires_action','processing')
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX empty_leg_payment_one_active_per_booking_unique ON empty_leg_payment_attempts (booking_id) WHERE status IN ('creating','pending','requires_action','processing')");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This financial migration is forward-only to prevent deletion of payment history.');
    }
};
