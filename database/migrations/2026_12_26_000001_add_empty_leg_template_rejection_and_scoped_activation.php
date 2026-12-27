<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_leg_contract_templates', function (Blueprint $table): void {
            $table->foreignId('rejected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampTz('test_activated_at')->nullable();
            $table->timestampTz('live_activated_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE empty_leg_contract_templates DROP CONSTRAINT IF EXISTS empty_leg_contract_template_status_check');
            DB::statement("ALTER TABLE empty_leg_contract_templates ADD CONSTRAINT empty_leg_contract_template_status_check CHECK (status IN ('draft','pending_approval','approved','rejected','active','superseded','retired'))");
        }
        // A legacy global active record has no verified environment classification.
        // Preserve its approval and historical activated_at, but require an explicit scoped activation.
        DB::table('empty_leg_contract_templates')->where('status', 'active')->update(['status' => 'approved']);
        DB::statement('DROP INDEX IF EXISTS empty_leg_contract_one_active_template_unique');
        DB::statement("CREATE UNIQUE INDEX empty_leg_contract_one_test_active_template_unique ON empty_leg_contract_templates ((test_activated_at IS NOT NULL)) WHERE test_activated_at IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX empty_leg_contract_one_live_active_template_unique ON empty_leg_contract_templates ((live_activated_at IS NOT NULL)) WHERE live_activated_at IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS empty_leg_contract_one_test_active_template_unique');
        DB::statement('DROP INDEX IF EXISTS empty_leg_contract_one_live_active_template_unique');
        DB::statement("CREATE UNIQUE INDEX empty_leg_contract_one_active_template_unique ON empty_leg_contract_templates ((status)) WHERE status = 'active'");
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE empty_leg_contract_templates DROP CONSTRAINT IF EXISTS empty_leg_contract_template_status_check');
            DB::statement("ALTER TABLE empty_leg_contract_templates ADD CONSTRAINT empty_leg_contract_template_status_check CHECK (status IN ('draft','pending_approval','approved','active','superseded','retired'))");
        }
        Schema::table('empty_leg_contract_templates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rejected_by_user_id');
            $table->dropColumn(['rejected_at', 'rejection_reason', 'test_activated_at', 'live_activated_at']);
        });
    }
};
