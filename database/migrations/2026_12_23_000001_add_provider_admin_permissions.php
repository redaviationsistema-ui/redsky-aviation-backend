<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('financial_permissions')) return;
        $permissions = [
            ['providers.directory.read', 'providers', 'directory.read', 'Consultar directorio comercial de proveedores.'],
            ['providers.detail.read', 'providers', 'detail.read', 'Consultar detalle y documentación comercial del proveedor.'],
            ['providers.approve', 'providers', 'approve', 'Aprobar comercialmente proveedores validados.'],
            ['providers.request_changes', 'providers', 'request_changes', 'Solicitar correcciones comerciales al proveedor.'],
            ['providers.reject', 'providers', 'reject', 'Rechazar solicitudes comerciales de proveedores.'],
            ['providers.suspend', 'providers', 'suspend', 'Suspender acceso comercial de proveedores.'],
            ['providers.audit.read', 'providers', 'audit.read', 'Consultar auditoría de decisiones comerciales de proveedores.'],
        ];
        $now = now();
        foreach ($permissions as [$code, $product, $action, $description]) {
            DB::table('financial_permissions')->updateOrInsert(['code' => $code], [
                'product' => $product, 'action' => $action, 'description' => $description,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only: provider permission catalog entries may have grant history.');
    }
};
