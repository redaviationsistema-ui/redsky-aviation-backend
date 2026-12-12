<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_leg_refunds', function (Blueprint $table) {
            $table->char('request_idempotency_hash', 64)->nullable()->unique();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason_details')->nullable();
        });

        Schema::table('empty_leg_financial_exceptions', function (Blueprint $table) {
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('resolution_note')->nullable();
        });

        Schema::create('empty_leg_financial_audits', function (Blueprint $table) {
            $table->id();
            $table->uuid('correlation_id')->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('resource_type', 80);
            $table->string('resource_id', 80)->nullable();
            $table->foreignId('booking_id')->nullable()->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained('empty_leg_payment_attempts')->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->constrained('empty_leg_refunds')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('result', 32);
            $table->timestampsTz();
            $table->index(['action', 'created_at']);
            $table->index(['resource_type', 'resource_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE empty_leg_refunds DROP CONSTRAINT IF EXISTS empty_leg_refund_values_check');
            DB::statement('ALTER TABLE empty_leg_refunds DROP CONSTRAINT IF EXISTS empty_leg_refund_attempt_reason_unique');
            DB::statement("ALTER TABLE empty_leg_refunds ADD CONSTRAINT empty_leg_refund_values_check CHECK (status IN ('pending','processing','succeeded','failed') AND reason IN ('late_payment','invalid_payment','admin_requested') AND currency IN ('MXN','USD') AND amount_minor > 0)");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Financial control migration is forward-only to preserve audit history.');
    }
};
