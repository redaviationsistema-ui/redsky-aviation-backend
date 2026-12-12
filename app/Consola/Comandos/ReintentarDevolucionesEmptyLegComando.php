<?php

namespace App\Consola\Comandos;

use App\Jobs\EmptyLegs\ProcessEmptyLegRefund;
use App\Modelos\EmptyLegRefund;
use Illuminate\Console\Command;

class ReintentarDevolucionesEmptyLegComando extends Command
{
    protected $signature = 'skygroup:retry-empty-leg-refunds';

    protected $description = 'Reintenta de forma idempotente devoluciones pendientes de Empty Legs.';

    public function handle(): int
    {
        EmptyLegRefund::query()->whereIn('status', ['pending', 'processing', 'failed'])
            ->where(function ($query) {
                $query->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now('UTC'));
            })
            ->where(function ($query) {
                $query->where('status', '!=', 'failed')->orWhere('retry_count', '<', 8);
            })
            ->orderBy('id')->chunkById(100, function ($refunds) {
                foreach ($refunds as $refund) {
                    ProcessEmptyLegRefund::dispatch((int) $refund->id);
                }
            });

        return self::SUCCESS;
    }
}
