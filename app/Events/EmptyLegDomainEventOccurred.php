<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class EmptyLegDomainEventOccurred
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly string $eventUuid,
        public readonly string $eventType,
        public readonly string $aggregateType,
        public readonly int $aggregateId,
    ) {}
}
