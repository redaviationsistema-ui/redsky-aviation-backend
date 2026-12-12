<?php

namespace App\Consola\Comandos;

use App\Jobs\EmptyLegs\ProcessEmptyLegOutboxEvent;
use App\Modelos\EmptyLegNotificationDelivery;
use App\Modelos\EmptyLegOutboxEvent;
use Illuminate\Console\Command;

class ProcesarEventosEmptyLegComando extends Command
{
    protected $signature = 'skygroup:process-empty-leg-notifications {--limit=100}';

    protected $description = 'Queue pending Empty Legs outbox events for safe notification delivery';

    public function handle(): int
    {
        if (! config('empty_legs.notifications_enabled', false)) {
            $this->line('Empty Leg notification delivery is disabled; persisted events remain pending.');

            return self::SUCCESS;
        }

        $limit = max(1, min(500, (int) $this->option('limit')));
        $staleAt = now('UTC')->subMinutes(10);
        $ids = EmptyLegOutboxEvent::query()
            ->whereNull('processed_at')
            ->where('attempts', '<', max(1, (int) config('empty_legs.notification_max_attempts', 6)))
            ->where(function ($query) use ($staleAt) {
                $query->where(function ($pending) {
                    $pending->whereIn('status', ['pending', 'failed'])
                        ->where(fn ($available) => $available->whereNull('available_at')->orWhere('available_at', '<=', now('UTC')));
                })->orWhere(fn ($stale) => $stale->where('status', 'processing')->where('updated_at', '<', $staleAt));
            })
            ->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            ProcessEmptyLegOutboxEvent::dispatch((int) $id)->onQueue('empty-legs-notifications');
        }

        $this->info('Queued '.$ids->count().' Empty Leg outbox events.');
        $review = EmptyLegNotificationDelivery::query()->where('status', 'failed')->count()
            + EmptyLegOutboxEvent::query()->where('status', 'failed')->count();
        if ($review > 0) {
            $this->warn($review.' Empty Leg event or channel deliveries require operator review.');
        }

        return self::SUCCESS;
    }
}
