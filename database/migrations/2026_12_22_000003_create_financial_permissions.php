<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 120)->unique();
            $table->string('product', 40)->index();
            $table->string('action', 100);
            $table->string('description', 255);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('user_financial_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('financial_permission_id')->constrained('financial_permissions')->restrictOnDelete();
            $table->foreignId('granted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 500);
            $table->timestamp('granted_at');
            $table->boolean('is_active')->default(true);
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoked_reason', 500)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'is_active']);
            $table->index(['financial_permission_id', 'is_active']);
            $table->index(['granted_by_user_id', 'granted_at']);
        });

        // PostgreSQL partial uniqueness retains revoked rows while allowing at most
        // one active grant for a user and permission.
        DB::statement('CREATE UNIQUE INDEX user_financial_permissions_one_active_idx ON user_financial_permissions (user_id, financial_permission_id) WHERE is_active = true');

        $permissions = [
            ['empty_legs.financial_reports.read', 'empty_legs', 'financial_reports.read', 'Consultar reportes financieros Empty Legs.'],
            ['empty_legs.payments.read', 'empty_legs', 'payments.read', 'Consultar pagos Empty Legs.'],
            ['empty_legs.refunds.read', 'empty_legs', 'refunds.read', 'Consultar reembolsos Empty Legs.'],
            ['empty_legs.exceptions.read', 'empty_legs', 'exceptions.read', 'Consultar excepciones financieras Empty Legs.'],
            ['empty_legs.test_access.accounts.read', 'empty_legs', 'test_access.accounts.read', 'Consultar autorizaciones TEST de clientes Empty Legs.'],
            ['empty_legs.test_access.accounts.authorize', 'empty_legs', 'test_access.accounts.authorize', 'Autorizar clientes para Empty Legs TEST.'],
            ['empty_legs.test_access.accounts.revoke', 'empty_legs', 'test_access.accounts.revoke', 'Revocar autorizaciones TEST de clientes Empty Legs.'],
            ['empty_legs.test_access.providers.read', 'empty_legs', 'test_access.providers.read', 'Consultar autorizaciones TEST de proveedores Empty Legs.'],
            ['empty_legs.test_access.providers.authorize', 'empty_legs', 'test_access.providers.authorize', 'Autorizar proveedores para Empty Legs TEST.'],
            ['empty_legs.test_access.providers.revoke', 'empty_legs', 'test_access.providers.revoke', 'Revocar autorizaciones TEST de proveedores Empty Legs.'],
            ['empty_legs.test_access.audit.read', 'empty_legs', 'test_access.audit.read', 'Consultar auditoría de autorizaciones Empty Legs TEST.'],
            ['empty_legs.refunds.create', 'empty_legs', 'refunds.create', 'Solicitar reembolsos Empty Legs.'],
            ['empty_legs.payments.reconcile', 'empty_legs', 'payments.reconcile', 'Conciliar pagos Empty Legs.'],
            ['empty_legs.refunds.reconcile', 'empty_legs', 'refunds.reconcile', 'Conciliar reembolsos Empty Legs.'],
            ['empty_legs.exceptions.resolve', 'empty_legs', 'exceptions.resolve', 'Resolver excepciones financieras Empty Legs.'],
            ['financial_permissions.read', 'platform', 'financial_permissions.read', 'Consultar el catálogo y asignaciones de permisos financieros.'],
            ['financial_permissions.assign', 'platform', 'financial_permissions.assign', 'Asignar permisos financieros a otros administradores.'],
            ['financial_permissions.revoke', 'platform', 'financial_permissions.revoke', 'Revocar permisos financieros.'],
        ];

        $now = now();
        DB::table('financial_permissions')->insert(array_map(static fn (array $permission): array => [
            'code' => $permission[0], 'product' => $permission[1], 'action' => $permission[2],
            'description' => $permission[3], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $permissions));
    }

    public function down(): void
    {
        throw new RuntimeException('Financial permission migration is forward-only to preserve grant and revocation history.');
    }
};
