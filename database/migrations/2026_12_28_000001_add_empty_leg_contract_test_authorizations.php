<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empty_leg_contract_test_authorizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('empty_leg_booking_id')->constrained('empty_leg_bookings')->restrictOnDelete();
            $table->foreignId('authorized_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('template_version', 80);
            $table->string('status', 20)->default('active');
            $table->string('reason', 500);
            $table->timestampTz('authorized_at');
            $table->timestampTz('expires_at');
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revoked_reason', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestampsTz();
            $table->index(['empty_leg_booking_id', 'status', 'expires_at'], 'empty_leg_contract_test_auth_lookup_idx');
        });
        DB::statement("ALTER TABLE empty_leg_contract_test_authorizations ADD CONSTRAINT empty_leg_contract_test_auth_status_check CHECK (status IN ('active','revoked','expired'))");
        DB::statement("CREATE UNIQUE INDEX empty_leg_contract_test_auth_one_active_idx ON empty_leg_contract_test_authorizations (empty_leg_booking_id) WHERE status = 'active'");

        $now = now();
        DB::table('financial_permissions')->insertOrIgnore([
            ['code' => 'empty_legs.test_contracts.read', 'product' => 'empty_legs', 'action' => 'test_contracts.read', 'description' => 'Consultar autorizaciones contractuales TEST Empty Legs.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'empty_legs.test_contracts.authorize', 'product' => 'empty_legs', 'action' => 'test_contracts.authorize', 'description' => 'Autorizar una reservación sintética Empty Legs para firma DocuSign DEMO.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'empty_legs.test_contracts.revoke', 'product' => 'empty_legs', 'action' => 'test_contracts.revoke', 'description' => 'Revocar autorización contractual TEST Empty Legs.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only to preserve Empty Legs TEST contract authorization history.');
    }
};
