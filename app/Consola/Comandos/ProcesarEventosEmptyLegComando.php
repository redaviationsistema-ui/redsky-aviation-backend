<?php

namespace App\Consola\Comandos;

use App\Jobs\EmptyLegs\ProcessEmptyLegOutboxEvent;
use App\Modelos\EmptyLegNotificationDelivery;
use App\Modelos\EmptyLegOutboxEvent;
use App\Servicios\EmptyLegs\EmptyLegNotificationDispatcher;
use App\Servicios\EmptyLegs\EmptyLegUtcTimestamp;
use Illuminate\Console\Command;

class ProcesarEventosEmptyLegComando extends Command
{
    protected $signature = 'skygroup:process-empty-leg-notifications {--limit=100} {--event-id= : Restrict this run to one known outbox event}';

    protected $description = 'Process pending Empty Legs operational events and eligible notification deliveries';

    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $nowUtc = now('UTC');
        $staleAt = $nowUtc->copy()->subMinutes(10);
        $query = EmptyLegOutboxEvent::query()
            ->whereNull('processed_at')
            ->where('attempts', '<', max(1, (int) config('empty_legs.notification_max_attempts', 6)))
            ->where(function ($query) use ($staleAt, $nowUtc) {
                $query->where(function ($pending) use ($nowUtc) {
                    $pending->whereIn('status', ['pending', 'failed'])
                        ->where(fn ($available) => $available->whereNull('available_at')->orWhereRaw(
                            EmptyLegUtcTimestamp::expression('available_at').' <= ?',
                            [$nowUtc->format('Y-m-d H:i:sP')],
                        ));
                })->orWhere(fn ($stale) => $stale->where('status', 'processing')->whereRaw(
                    EmptyLegUtcTimestamp::expression('updated_at').' < ?',
                    [$staleAt->format('Y-m-d H:i:sP')],
                ));
            });
        if ($eventId = filter_var($this->option('event-id'), FILTER_VALIDATE_INT)) {
            $query->whereKey($eventId);
        }
        $ids = $query->orderBy('id')->limit($limit)->pluck('id');

        $outcomes = ['processed' => 0, 'no_recipients' => 0, 'deferred' => 0, 'failed' => 0, 'not_claimed' => 0];
        $dispatcher = app(EmptyLegNotificationDispatcher::class);
        foreach ($ids as $id) {
            $outcome = (new ProcessEmptyLegOutboxEvent((int) $id))->handle($dispatcher);
            $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
        }

        $this->info(sprintf(
            'Processed %d Empty Leg outbox events (%d delivered, %d without recipients, %d deferred, %d failed).',
            array_sum($outcomes), $outcomes['processed'], $outcomes['no_recipients'], $outcomes['deferred'], $outcomes['failed'],
        ));
        $review = EmptyLegNotificationDelivery::query()->where('status', 'failed')->count()
            + EmptyLegOutboxEvent::query()->where('status', 'failed')->count();
        if ($review > 0) {
            $this->warn($review.' Empty Leg event or channel deliveries require operator review.');
        }

        return self::SUCCESS;
    }
}
