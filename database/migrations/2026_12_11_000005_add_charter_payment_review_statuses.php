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
        DB::statement('ALTER TABLE reservations DROP CONSTRAINT IF EXISTS reservations_status_check');
        DB::statement("ALTER TABLE reservations ADD CONSTRAINT reservations_status_check CHECK (status IN ('pending_payment','paid','confirmed','in_progress','completed','cancelled','payment_review_required'))");
        DB::statement('ALTER TABLE flight_requests DROP CONSTRAINT IF EXISTS flight_requests_status_check');
        DB::statement("ALTER TABLE flight_requests ADD CONSTRAINT flight_requests_status_check CHECK (status IN ('pending','matched','quoted','reserved','cancelled','expired','draft','borrador','package_selected','paquete elegido','provider_pending','proveedor por confirmar','provider_accepted','proveedor aceptado','contract_pending','contrato pendiente','contract_signed','contrato firmado','payment_pending','pago pendiente','payment_confirmed','pago confirmado','flight_confirmed','vuelo confirmado','tracking_live','tracking en vivo','completed','finalizada','rejected','rechazada','payment_review_required'))");
        DB::statement('ALTER TABLE flight_requests DROP CONSTRAINT IF EXISTS flight_requests_workflow_status_check');
        DB::statement("ALTER TABLE flight_requests ADD CONSTRAINT flight_requests_workflow_status_check CHECK (workflow_status IS NULL OR workflow_status IN ('pendiente','en_validacion','buscando_operador','operador_asignado','aceptada','rechazada','sin_opciones_disponibles','cotizada','provider_pending','provider_accepted','contract_pending','contract_signed','payment_pending','payment_confirmed','flight_confirmed','tracking_live','completed','cancelled','expired','reserva solicitada','proveedor por confirmar','proveedor aceptado','contrato pendiente','contrato firmado','pago pendiente','pago confirmado','vuelo confirmado','tracking en vivo','finalizada','cancelada','expirada','payment_review_required'))");
    }

    public function down(): void
    {
        throw new RuntimeException('Charter payment review statuses are forward-only to preserve exception state.');
    }
};
