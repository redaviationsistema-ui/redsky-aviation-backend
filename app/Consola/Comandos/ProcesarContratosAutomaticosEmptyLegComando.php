<?php

namespace App\Consola\Comandos;

use App\Jobs\EmptyLegs\GenerateEligibleEmptyLegContract;
use App\Modelos\EmptyLegBooking;
use App\Servicios\EmptyLegs\EmptyLegContractAutomationPolicy;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use Illuminate\Console\Command;

final class ProcesarContratosAutomaticosEmptyLegComando extends Command
{
    protected $signature = 'skygroup:process-empty-leg-auto-contracts {--limit=100} {--execute : Queue eligible TEST PDF generations after showing a safe candidate count}';

    protected $description = 'Queue idempotent PDF generation for already-paid, eligible synthetic TEST bookings; never charges or creates DocuSign envelopes.';

    public function handle(EmptyLegContractAutomationPolicy $policy, EmptyLegContractService $contracts): int
    {
        if (! $policy->enabled('test')) {
            $this->error('TEST automatic generation is disabled or persisted financial-scope isolation is not verified.');

            return self::FAILURE;
        }

        $limit = max(1, min(500, (int) $this->option('limit')));
        $eligible = [];
        EmptyLegBooking::query()->where('is_test', true)->chunkById(100, function ($bookings) use (&$eligible, $contracts, $limit): bool {
            foreach ($bookings as $booking) {
                $state = $contracts->state($booking);
                if ($state['eligible'] && $state['actions']['generate']) $eligible[] = $booking;
                if (count($eligible) >= $limit) return false;
            }

            return true;
        });

        $this->info(count($eligible).' eligible synthetic TEST booking(s) found; no payments will be initiated.');
        if (! $this->option('execute')) {
            $this->comment('Dry run only. Pass --execute to queue idempotent PDF generation.');

            return self::SUCCESS;
        }

        foreach ($eligible as $booking) {
            GenerateEligibleEmptyLegContract::dispatch(
                (int) $booking->id,
                'backfill:'.$booking->id.':'.($contracts->approvedTemplateVersion($booking) ?? 'unavailable'),
            )->onConnection('database')->onQueue('empty-legs-contracts');
        }

        $this->info(count($eligible).' PDF generation job(s) queued. Existing contracts and documents are reused by the generation service.');

        return self::SUCCESS;
    }
}
