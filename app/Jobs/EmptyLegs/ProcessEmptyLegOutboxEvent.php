<?php

namespace App\Jobs\EmptyLegs;

use App\Modelos\EmptyLegOutboxEvent;
use App\Servicios\EmptyLegs\EmptyLegNotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ProcessEmptyLegOutboxEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly int $eventId) {}

    public function handle(EmptyLegNotificationDispatcher $dispatcher): void
    {
        if (! config('empty_legs.notifications_enabled', false)) {
            return;
        }

        $event = DB::transaction(function () {
            $row = EmptyLegOutboxEvent::query()->whereKey($this->eventId)->lockForUpdate()->first();
            if (! $row || $row->processed_at || (int) $row->attempts >= max(1, (int) config('empty_legs.notification_max_attempts', 6))) {
                return null;
            }
            if ($row->available_at?->isFuture()) {
                return null;
            }
            if ($row->status === 'processing' && $row->updated_at?->gt(now('UTC')->subMinutes(10))) {
                return null;
            }
            if (! in_array($row->status, ['pending', 'failed', 'processing'], true)) {
                return null;
            }
            $row->status = 'processing';
            $row->attempts = (int) $row->attempts + 1;
            $row->last_error = null;
            $row->save();

            return $row;
        }, 3);

        if (! $event) {
            return;
        }

        try {
            $dispatcher->dispatch($event);
            $event->forceFill(['status' => 'processed', 'processed_at' => now('UTC'), 'available_at' => null, 'last_error' => null])->save();
        } catch (Throwable $error) {
            $attempts = (int) $event->attempts;
            $max = max(1, (int) config('empty_legs.notification_max_attempts', 6));
            $event->forceFill([
                'status' => $attempts >= $max ? 'failed' : 'pending',
                'available_at' => $attempts >= $max ? null : now('UTC')->addSeconds(min(3600, 30 * (2 ** min(10, $attempts - 1)))),
                'last_error' => Str::limit(preg_replace('/[^a-zA-Z0-9_.-]/', '_', $error->getMessage()) ?: 'delivery_error', 500, ''),
            ])->save();
            report($error);
        }
    }
}
