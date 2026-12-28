<?php

namespace App\Jobs\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Servicios\EmptyLegs\EmptyLegContractAutomationPolicy;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class GenerateEligibleEmptyLegContract implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public readonly int $bookingId, public readonly string $sourceKey) {}

    public function handle(EmptyLegContractAutomationPolicy $policy, EmptyLegContractService $contracts): void
    {
        $booking = EmptyLegBooking::query()->find($this->bookingId);
        if (! $booking) return;
        $scope = (bool) $booking->is_test ? 'test' : 'live';
        if (! $policy->enabled($scope)) return;
        $contracts->requestGeneration(
            (int) $booking->id,
            (int) $booking->client_id,
            null,
            'auto-empty-leg-contract:'.$this->sourceKey,
        );
    }
}
