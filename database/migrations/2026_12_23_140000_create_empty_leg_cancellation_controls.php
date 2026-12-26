<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_refund_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 80)->unique();
            $table->string('trigger', 80);
            $table->unsignedSmallInteger('refund_percent');
            $table->string('status', 24)->default('draft');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('approval_reference', 160)->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'trigger'], 'empty_leg_refund_policies_state_trigger_idx');
        });

        DB::statement('ALTER TABLE empty_leg_refund_policies ADD CONSTRAINT empty_leg_refund_policy_values_check CHECK (refund_percent <= 100 AND status IN (\'draft\',\'pending_approval\',\'approved\',\'active\',\'retired\') AND "trigger" IN (\'contract_rejected_before_signature\'))');

        DB::statement('CREATE UNIQUE INDEX empty_leg_refund_policy_one_per_trigger_unique ON empty_leg_refund_policies ("trigger") WHERE status = \'active\'');

        Schema::create('empty_leg_cancellation_cases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('booking_id')->unique()->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->foreignId('contract_id')->constrained('empty_leg_contracts')->restrictOnDelete();
            $table->foreignId('payment_attempt_id')->constrained('empty_leg_payment_attempts')->restrictOnDelete();
            $table->foreignId('refund_policy_id')->nullable()->constrained('empty_leg_refund_policies')->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->unique()->constrained('empty_leg_refunds')->restrictOnDelete();
            $table->string('financial_scope', 8);
            $table->string('status', 32)->default('cancellation_requested');
            $table->string('contract_rejection_reason', 500)->nullable();
            $table->string('cancellation_reason', 1000);
            $table->unsignedBigInteger('proposed_amount_minor')->nullable();
            $table->unsignedBigInteger('approved_amount_minor')->nullable();
            $table->char('currency', 3);
            $table->char('request_idempotency_hash', 64)->unique();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('authorized_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('authorization_reference', 160)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('authorized_at')->nullable();
            $table->timestampTz('refund_requested_at')->nullable();
            $table->timestampTz('refund_completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('seat_released_at')->nullable();
            $table->timestampsTz();
            $table->index(['financial_scope', 'status', 'requested_at'], 'empty_leg_cancel_scope_status_requested_idx');
        });

        DB::statement("ALTER TABLE empty_leg_cancellation_cases ADD CONSTRAINT empty_leg_cancellation_case_values_check CHECK (financial_scope IN ('test','live') AND status IN ('cancellation_requested','pending_policy','pending_approval','refund_approved','refund_processing','refund_completed','cancelled','review_required','declined') AND currency IN ('MXN','USD') AND (proposed_amount_minor IS NULL OR proposed_amount_minor >= 0) AND (approved_amount_minor IS NULL OR approved_amount_minor >= 0))");
    }

    public function down(): void
    {
        throw new RuntimeException('Empty Legs cancellation controls are forward-only.');
    }
};
