<?php

namespace App\Servicios\EmptyLegs;

use App\Events\EmptyLegDomainEventOccurred;
use App\Modelos\EmptyLegOutboxEvent as OutboxRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmptyLegEventOutbox
{
    public function record(
        string $type,
        string $aggregateType,
        int $aggregateId,
        string $idempotencyKey,
        array $payload = [],
    ): OutboxRecord {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn () => $this->record($type, $aggregateType, $aggregateId, $idempotencyKey, $payload), 3);
        }

        $record = OutboxRecord::query()->createOrFirst(
            ['idempotency_key' => $idempotencyKey],
            [
                'event_uuid' => (string) Str::uuid(),
                'event_type' => $type,
                'aggregate_type' => $aggregateType,
                'aggregate_id' => $aggregateId,
                'payload' => $payload,
                'status' => 'pending',
                'occurred_at' => now('UTC'),
                'available_at' => now('UTC'),
            ],
        );

        if ($record->wasRecentlyCreated) {
            $event = new EmptyLegDomainEventOccurred(
                $record->event_uuid,
                $record->event_type,
                $record->aggregate_type,
                (int) $record->aggregate_id,
            );
            DB::afterCommit(static fn () => event($event));
        }

        return $record;
    }
}
