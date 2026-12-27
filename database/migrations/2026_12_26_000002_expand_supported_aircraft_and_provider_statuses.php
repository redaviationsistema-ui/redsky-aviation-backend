<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement('ALTER TABLE aircraft DROP CONSTRAINT IF EXISTS aircraft_status_check');
            DB::statement("ALTER TABLE aircraft ADD CONSTRAINT aircraft_status_check CHECK (status IN ('active', 'inactive', 'maintenance', 'blocked', 'trial_active'))");

            DB::statement('ALTER TABLE providers DROP CONSTRAINT IF EXISTS providers_approval_status_check');
            DB::statement("ALTER TABLE providers ADD CONSTRAINT providers_approval_status_check CHECK (approval_status IN ('pending', 'approved', 'rejected', 'suspended', 'changes_requested'))");
        });
    }

    public function down(): void
    {
        throw new LogicException('This migration is forward-only. Reverting operational status constraints requires a separately reviewed migration.');
    }
};
