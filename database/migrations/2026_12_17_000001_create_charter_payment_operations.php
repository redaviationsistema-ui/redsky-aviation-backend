<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charter_payment_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->restrictOnDelete();
            $table->foreignId('flight_request_id')->constrained('flight_requests')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->char('obligation_fingerprint', 64);
            $table->string('channel', 24);
            $table->string('state', 40)->default('creating');
            $table->unsignedInteger('generation')->default(1);
            $table->string('stripe_idempotency_key', 255)->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->json('request_payload');
            $table->json('response_payload')->nullable();
            $table->text('client_secret')->nullable();
            $table->string('stripe_payment_intent_id')->nullable()->index();
            $table->string('stripe_checkout_session_id')->nullable()->index();
            $table->string('safe_retry_evidence', 80)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['reservation_id', 'obligation_fingerprint', 'generation'], 'charter_payment_generation_unique');
            $table->index(['reservation_id', 'state'], 'charter_payment_active_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charter_payment_operations');
    }
};
