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

        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    -- Match the exact constraint name: the previous broad definition search
    -- could remove workflow_status instead and leave this name in place.
    ALTER TABLE flight_requests
        DROP CONSTRAINT IF EXISTS flight_requests_status_check;

    -- Add the new expanded CHECK constraint for the status column
    ALTER TABLE flight_requests
        ADD CONSTRAINT flight_requests_status_check
        CHECK (
            status IN (
                'pending',
                'matched',
                'quoted',
                'reserved',
                'cancelled',
                'expired',
                'draft',
                'borrador',
                'package_selected',
                'paquete elegido',
                'provider_pending',
                'proveedor por confirmar',
                'provider_accepted',
                'proveedor aceptado',
                'contract_pending',
                'contrato pendiente',
                'contract_signed',
                'contrato firmado',
                'payment_pending',
                'pago pendiente',
                'payment_confirmed',
                'pago confirmado',
                'flight_confirmed',
                'vuelo confirmado',
                'tracking_live',
                'tracking en vivo',
                'completed',
                'finalizada',
                'rejected',
                'rechazada'
            )
        );
END
$$;
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE flight_requests DROP CONSTRAINT IF EXISTS flight_requests_status_check;
SQL);
    }
};
