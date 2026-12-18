<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charter_manual_payment_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->restrictOnDelete();
            $table->foreignId('flight_request_id')->constrained('flight_requests')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('method', 40);
            $table->string('institution', 160)->nullable();
            $table->text('reference_encrypted')->nullable();
            $table->char('reference_hash', 64)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestampTz('received_at');
            $table->string('status', 24)->default('review_required');
            $table->string('review_code', 80)->nullable();
            $table->string('evidence_disk', 40)->nullable();
            $table->string('evidence_path', 500)->nullable();
            $table->string('evidence_mime', 100)->nullable();
            $table->unsignedBigInteger('evidence_size')->nullable();
            $table->char('evidence_sha256', 64)->nullable();
            $table->text('notes')->nullable();
            $table->char('idempotency_key_hash', 64);
            $table->char('payload_hash', 64);
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['created_by', 'idempotency_key_hash'], 'charter_manual_receipt_idempotency_unique');
            $table->index(['reservation_id', 'status']);
            $table->index(['reference_hash', 'status']);
            $table->index(['evidence_sha256', 'status']);
        });

        Schema::create('charter_manual_payment_identity_claims', function (Blueprint $table) {
            $table->id();
            $table->string('identity_type', 20);
            $table->char('identity_hash', 64);
            $table->foreignId('reservation_id')->constrained('reservations')->restrictOnDelete();
            $table->foreignId('receipt_id')->constrained('charter_manual_payment_receipts')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['identity_type', 'identity_hash'], 'charter_manual_identity_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Manual Charter payment evidence is forward-only.');
    }
};
