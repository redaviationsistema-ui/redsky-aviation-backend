<?php

namespace App\Consola\Comandos;

use App\Enumeraciones\EmptyLegBookingStatus;
use App\Enumeraciones\EmptyLegFinancialStatus;
use App\Modelos\EmptyLegBooking;
use App\Servicios\EmptyLegs\EmptyLegEventOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DetectarRecordatoriosEmptyLegComando extends Command
{
    protected $signature = 'skygroup:scan-empty-leg-reminders {--limit=500}';

    protected $description = 'Persist configured Empty Legs reminders in the transactional outbox';

    public function handle(EmptyLegEventOutbox $events): int
    {
        $config = (array) config('empty_legs.notification_reminders', []);
        $now = CarbonImmutable::now('UTC');
        $limit = max(1, min(2000, (int) $this->option('limit')));
        $created = 0;

        $holdMinutes = max(0, (int) ($config['hold_minutes_before_expiry'] ?? 0));
        if ($holdMinutes > 0) {
            $query = EmptyLegBooking::query()->where('status', EmptyLegBookingStatus::Held->value)
                ->where('is_test', false)
                ->where('financial_status', EmptyLegFinancialStatus::Unpaid->value)
                ->where('expires_at', '>', $now->format('Y-m-d H:i:sP'))
                ->where('expires_at', '<=', $now->addMinutes($holdMinutes)->format('Y-m-d H:i:sP'))
                ->whereDoesntHave('paymentAttempts', fn (Builder $attempts) => $attempts->whereIn('status', ['creating', 'pending', 'requires_action', 'processing']))
                ->with('publication')->limit($limit);
            foreach ($query->get() as $booking) {
                $created += $this->record($events, $booking, 'empty_legs.booking.expiry_reminder',
                    'hold-reminder:'.$booking->id.':'.$booking->expires_at->getTimestamp().':'.$holdMinutes);
            }
        }

        foreach (array_unique(array_filter(array_map('intval', (array) ($config['balance_hours_before_due'] ?? [])), fn ($n) => $n > 0)) as $hours) {
            $query = $this->confirmedBookings()->whereNotNull('balance_due_at')
                ->where('balance_due_at', '>', $now->format('Y-m-d H:i:sP'))
                ->where('balance_due_at', '<=', $now->addHours($hours)->format('Y-m-d H:i:sP'))
                ->whereRaw('paid_minor < total_minor')->with('publication')->limit($limit);
            foreach ($query->get() as $booking) {
                $created += $this->record($events, $booking, 'empty_legs.booking.balance_reminder',
                    'balance-reminder:'.$booking->id.':'.$booking->balance_due_at->getTimestamp().':'.$hours);
            }
        }

        foreach (array_unique(array_filter(array_map('intval', (array) ($config['flight_hours_before_departure'] ?? [])), fn ($n) => $n > 0)) as $hours) {
            $query = $this->confirmedBookings()->whereHas('publication.emptyLeg', fn (Builder $leg) => $leg
                ->where('departure_at', '>', $now->format('Y-m-d H:i:sP'))
                ->where('departure_at', '<=', $now->addHours($hours)->format('Y-m-d H:i:sP')))
                ->with('publication.emptyLeg')->limit($limit);
            foreach ($query->get() as $booking) {
                $departure = $booking->publication->emptyLeg->departure_at;
                $created += $this->record($events, $booking, 'empty_legs.flight.reminder',
                    'flight-reminder:'.$booking->id.':'.$departure->getTimestamp().':'.$hours);
            }
        }

        $this->info("Persisted {$created} new reminder events.");

        return self::SUCCESS;
    }

    private function confirmedBookings(): Builder
    {
        return EmptyLegBooking::query()->where('status', EmptyLegBookingStatus::Confirmed->value)
            ->where('is_test', false)
            ->whereNotIn('financial_status', [EmptyLegFinancialStatus::ReviewRequired->value, EmptyLegFinancialStatus::RefundPending->value,
                EmptyLegFinancialStatus::Refunded->value, EmptyLegFinancialStatus::PartiallyRefunded->value]);
    }

    private function record(EmptyLegEventOutbox $events, EmptyLegBooking $booking, string $type, string $key): int
    {
        return DB::transaction(function () use ($events, $booking, $type, $key): int {
            $event = $events->record($type, 'booking', (int) $booking->id, $key,
                ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);

            return $event->wasRecentlyCreated ? 1 : 0;
        }, 3);
    }
}
