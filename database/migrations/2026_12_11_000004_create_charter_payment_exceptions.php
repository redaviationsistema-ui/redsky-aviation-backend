<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charter_payment_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->restrictOnDelete();
            $table->foreignId('flight_request_id')->nullable()->constrained('flight_requests')->restrictOnDelete();
            $table->string('stripe_payment_intent_id')->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 16)->default('open');
            $table->string('code', 80);
            $table->json('details')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });

    }

    public function down(): void
    {
        throw new RuntimeException('Charter payment exception history is forward-only.');
    }
};
