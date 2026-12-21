<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_contracts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('empty_leg_booking_id')->unique()->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->uuid('contract_uuid')->unique();
            $table->string('status', 32)->default('pending_settlement');
            $table->string('template_version', 80)->nullable();
            $table->unsignedSmallInteger('current_document_version')->default(0);
            $table->jsonb('snapshot')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->jsonb('failure_details')->nullable();
            $table->timestampTz('generated_at')->nullable();
            $table->timestampTz('sent_for_signature_at')->nullable();
            $table->timestampTz('signed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'updated_at'], 'empty_leg_contract_status_updated_idx');
        });

        Schema::create('empty_leg_contract_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contract_id')->constrained('empty_leg_contracts')->restrictOnDelete();
            $table->unsignedSmallInteger('version');
            $table->string('template_version', 80);
            $table->jsonb('snapshot');
            $table->string('pdf_private_path', 500)->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->string('docusign_envelope_id', 120)->nullable()->unique();
            $table->string('signature_status', 24)->default('not_started');
            $table->string('signed_pdf_private_path', 500)->nullable();
            $table->char('signed_pdf_sha256', 64)->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->jsonb('failure_details')->nullable();
            $table->timestampTz('generated_at')->nullable();
            $table->timestampTz('sent_for_signature_at')->nullable();
            $table->timestampTz('signed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['contract_id', 'version'], 'empty_leg_contract_document_version_unique');
        });

        Schema::create('empty_leg_contract_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contract_id')->nullable()->constrained('empty_leg_contracts')->restrictOnDelete();
            $table->foreignId('empty_leg_booking_id')->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 80);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->string('reason_code', 80)->nullable();
            $table->char('idempotency_key_hash', 64)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['empty_leg_booking_id', 'created_at'], 'empty_leg_contract_events_booking_created_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Empty Legs contract history is forward-only.');
    }
};
