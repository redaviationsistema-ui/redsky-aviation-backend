<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_contract_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 80)->unique();
            $table->string('status', 24)->default('draft');
            $table->string('view_name', 120)->default('pdf.empty_leg_contract');
            $table->char('view_sha256', 64);
            $table->jsonb('company_snapshot');
            $table->jsonb('legal_sections');
            $table->char('legal_content_sha256', 64)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approval_reference', 160)->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'activated_at'], 'empty_leg_contract_templates_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE empty_leg_contract_templates ADD CONSTRAINT empty_leg_contract_template_status_check CHECK (status IN ('draft','pending_approval','approved','active','superseded','retired'))");
            DB::statement("CREATE UNIQUE INDEX empty_leg_contract_one_active_template_unique ON empty_leg_contract_templates ((status)) WHERE status = 'active'");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Empty Legs template approval history is forward-only.');
    }
};
