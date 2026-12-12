<?php

namespace App\Jobs\EmptyLegs;

use App\Servicios\EmptyLegs\EmptyLegRefundService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessEmptyLegRefund implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $refundId) {}

    public function handle(EmptyLegRefundService $refunds): void
    {
        $refunds->process($this->refundId);
    }
}
