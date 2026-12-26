<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_terms_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 80)->unique();
            $table->text('content');
            $table->char('content_sha256', 64);
            $table->string('status', 16)->default('draft');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approval_reference', 160)->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'activated_at'], 'empty_leg_terms_status_activated_idx');
        });
        DB::statement("CREATE UNIQUE INDEX empty_leg_terms_one_active_idx ON empty_leg_terms_versions ((status)) WHERE status = 'active'");

        Schema::create('empty_leg_terms_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('booking_id')->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('terms_version_id')->constrained('empty_leg_terms_versions')->restrictOnDelete();
            $table->char('terms_sha256', 64);
            $table->timestampTz('accepted_at');
            $table->string('acceptance_method', 40);
            $table->char('idempotency_key_hash', 64);
            $table->jsonb('evidence');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['booking_id', 'terms_version_id'], 'empty_leg_terms_booking_version_unique');
            $table->index(['user_id', 'accepted_at'], 'empty_leg_terms_user_accepted_idx');
            $table->index('idempotency_key_hash', 'empty_leg_terms_acceptance_idempotency_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Empty Legs terms acceptance evidence is append-only and forward-only.');
    }
};
