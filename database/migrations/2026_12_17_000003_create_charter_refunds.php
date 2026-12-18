<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charter_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignId('reservation_id')->constrained('reservations')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('provider', 20)->default('stripe');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 24)->default('processing');
            $table->string('reason', 500);
            $table->string('stripe_refund_id')->nullable()->unique();
            $table->text('manual_reference_encrypted')->nullable();
            $table->char('manual_reference_hash', 64)->nullable()->unique();
            $table->string('evidence_disk', 40)->nullable();
            $table->string('evidence_path', 500)->nullable();
            $table->char('evidence_sha256', 64)->nullable();
            $table->char('idempotency_key_hash', 64)->unique();
            $table->json('provider_evidence')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampsTz();
            $table->index(['reservation_id', 'status']);
            $table->index(['payment_id', 'status']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Charter refund history is forward-only.');
    }
};
