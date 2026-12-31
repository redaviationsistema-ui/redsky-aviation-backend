<?php

namespace App\Http\Controladores;

use App\Modelos\CalificacionServicio;
use App\Modelos\Comision;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\Operacion;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Billing\FlightMembershipService;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Servicios\Contratos\ContratoReservaServicio;
use App\Servicios\Contratos\DocuSignServicio;
use App\Servicios\Operaciones\ReservationLifecycleService;
use App\Servicios\Pagos\ReservationPaymentAuthorizationService;
use App\Servicios\Pagos\CharterFinancialSummaryService;
use App\Servicios\Reservas\CommercialSnapshotService;
use App\Servicios\Reservas\IdempotencyService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;

class ReservaControlador extends ControladorBase
{
    public function __construct(
        private readonly AircraftAvailabilityService $aircraftAvailabilityService,
        private readonly FlightMembershipService $flightMembershipService,
        private readonly ReservationLifecycleService $reservationLifecycleService,
        private readonly ReservationPaymentAuthorizationService $paymentAuthorizationService,
        private readonly CharterFinancialSummaryService $charterFinancialSummaryService,
        private readonly CommercialSnapshotService $commercialSnapshotService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    public function contractAliasRetired(Request $request)
    {
        return response()->json([
            'success' => false,
            'code' => 'LEGACY_CONTRACT_ALIAS_RETIRED',
            'message' => 'Esta ruta fue retirada porque su identificador esperaba reservation_id bajo un nombre ambiguo. Usa /cliente/reservas/{reservationId}/contrato o /client/reservations/{reservationId}/contract.',
        ], 410);
    }


    public function index(Request $request)
    {
        $query = Reserva::with([
            'quote',
            'aircraft',
            'provider.user',
            'flightRequest',
            'payments' => fn ($payments) => $payments->latest('id'),
        ])->latest();

        if ($request->user()->hasRole('client') && ! $request->user()->hasRole('admin')) {
            $query->where('client_id', $request->user()->id);
        }

        $reservations = $query->paginate(20);
        $rows = $reservations->getCollection();
        $financialSummaries = $this->charterFinancialSummaryService->summarizeMany($rows);
        $reservations->setCollection($rows->map(function (Reserva $reservation) use ($financialSummaries) {
            $reservation = $this->appendReservationStripeState(
                $this->normalizeStripePendingReservationState($reservation)
            );
            $summary = $financialSummaries[$reservation->id] ?? [];
            $reservation->setAttribute('financial_status', $summary['financial_status'] ?? 'information_unavailable');
            $reservation->setAttribute('refund_status', $summary['refund_status'] ?? 'none');
            return $reservation;
        }));

        return $this->ok(['reservations' => $reservations]);
    }

    public function providerIndex(Request $request)
    {
        $provider = $request->user()->provider;
        abort_if(! $provider, 404);

        return $this->ok([
            'reservations' => Reserva::with(['quote', 'aircraft', 'client'])
                ->where('provider_id', $provider->id)
                ->latest()
                ->paginate(20),
        ]);
    }

    public function show(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);

        if ($request->user()->hasRole('client') && ! $request->user()->hasRole('admin')) {
            abort_if($reservation->client_id !== $request->user()->id, 403);
        }

        if ($request->user()->hasRole('provider') && ! $request->user()->hasRole('admin')) {
            abort_if($reservation->provider_id !== $request->user()->provider?->id, 403);
        }

        return $this->ok([
            'reservation' => $this->appendReservationStripeState(
                $this->normalizeStripePendingReservationState(
                    $reservation->load(['quote', 'aircraft', 'provider', 'flightRequest', 'legs', 'contract', 'review', 'payments'])
                )
            ),
        ]);
    }

    public function paymentAvailability(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);

        if ($request->user()->hasRole('client') && ! $request->user()->hasRole('admin')) {
            abort_if($reservation->client_id !== $request->user()->id, 403);
        }

        if ($request->user()->hasRole('provider') && ! $request->user()->hasRole('admin')) {
            abort_if($reservation->provider_id !== $request->user()->provider?->id, 403);
        }

        $availability = $reservation->is_test
            ? ['can_pay' => true, 'hold_valid' => true, 'reservation_booked' => false,
                'availability' => ['available' => true, 'scope' => 'test'], 'invalid_reason' => null]
            : $this->aircraftAvailabilityService->evaluateReservationPaymentAvailability($reservation, true);
        $authorization = $this->paymentAuthorizationService->evaluate($reservation, true);
        $mode = $reservation->is_test ? 'test' : 'live';
        $modeReady = true;
        $modeReason = null;
        try {
            $stripeScope = app(\App\Servicios\Pagos\CharterStripeModeResolver::class)
                ->forReservation($reservation, (int) $request->user()->id);
            $mode = $stripeScope['mode'];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $modeReady = false;
            $modeReason = trim((string) $exception->getMessage()) ?: 'stripe_mode_unavailable';
        }
        $paymentsEnabled = \App\Servicios\Pagos\CharterPaymentWriteSwitch::enabled()
            && (bool) config('charter_payments.'.$mode.'_payments_enabled', false);
        $publishableKey = trim((string) config($mode === 'test' ? 'services.stripe.test_publishable' : 'services.stripe.publishable'));
        $publishableKeyCompatible = preg_match('/^pk_'.preg_quote($mode, '/').'_[A-Za-z0-9]+$/', $publishableKey) === 1;
        $amountMinor = (int) round(((float) data_get($reservation->commercial_snapshot, 'total_amount', $reservation->total_amount)) * 100);
        $reasons = array_values(array_unique(array_filter([
            ...(array) ($authorization['blocking_reasons'] ?? []),
            ! ($availability['can_pay'] ?? false) ? (string) ($availability['invalid_reason'] ?? 'aircraft_unavailable') : null,
            ! $paymentsEnabled ? 'charter_payment_writes_disabled' : null,
            ! $modeReady ? $modeReason : null,
            ! $publishableKeyCompatible ? 'stripe_publishable_key_mode_mismatch' : null,
            $amountMinor < 1 ? 'charter_amount_invalid' : null,
        ])));
        $paymentsAvailable = $reasons === [];

        return $this->ok([
            ...$availability,
            'can_pay' => $paymentsAvailable,
            'payment_mode' => $mode,
            'payments_enabled' => $paymentsEnabled,
            'payments_available' => $paymentsAvailable,
            'stripe_key_present' => $publishableKeyCompatible,
            'stripe_publishable_key' => $paymentsAvailable ? $publishableKey : null,
            'actions' => $paymentsAvailable ? ['full' => ['allowed' => true, 'amount_minor' => $amountMinor]] : [],
            'unavailable_reasons' => $reasons,
            'code' => ! $modeReady ? $modeReason : null,
            'message' => ! $modeReady
                ? 'La configuración de pagos Stripe para el ambiente asignado no está disponible. No se inició ningún cobro; inténtalo más tarde o contacta a soporte.'
                : $this->paymentAvailabilityMessage((string) ($availability['invalid_reason'] ?? ''), $paymentsAvailable),
        ]);
    }

    public function paymentAuthorization(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);

        $authorization = $this->paymentAuthorizationService->evaluate($reservation, true);

        $storedStripeOperation = \App\Modelos\CharterPaymentOperation::query()
            ->where('reservation_id', $reservation->id)
            ->orderByDesc('generation')
            ->first(['id', 'stripe_mode', 'livemode', 'generation', 'state']);
        $attemptedPaymentMode = $storedStripeOperation
            ? (string) $storedStripeOperation->stripe_mode
            : ($reservation->is_test ? 'test' : 'live');
        $selectedSecretVariable = match ($attemptedPaymentMode) {
            'test' => 'STRIPE_TEST_SECRET_KEY',
            'live' => 'STRIPE_SECRET_KEY',
            default => null,
        };
        $selectedSecretValue = $attemptedPaymentMode === 'test'
            ? trim((string) config('services.stripe.test_secret'))
            : ($attemptedPaymentMode === 'live' ? trim((string) config('services.stripe.secret')) : '');
        $selectedSecretType = match (true) {
            $selectedSecretValue === '' => 'absent',
            $attemptedPaymentMode === 'test'
                && preg_match('/^sk_test_[A-Za-z0-9_]+$/D', $selectedSecretValue) === 1 => 'TEST',
            $attemptedPaymentMode === 'live'
                && preg_match('/^(?:sk|rk)_live_[A-Za-z0-9_]+$/D', $selectedSecretValue) === 1 => 'LIVE',
            preg_match('/^(?:sk|rk)_(?:test|live)_[A-Za-z0-9_]+$/D', $selectedSecretValue) === 1 => 'opposite_mode',
            default => 'invalid',
        };

        $stripeModeError = null;
        $stripeModeErrorStatus = 503;
        $stripeMode = null;
        if ($authorization['authorized'] ?? false) {
            try {
                $stripeScope = app(\App\Servicios\Pagos\CharterStripeModeResolver::class)
                    ->forReservation($reservation, (int) $request->user()->id);
                $stripeMode = $stripeScope['mode'];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $stripeModeError = trim((string) $exception->getMessage()) ?: 'STRIPE_CONFIGURATION_UNAVAILABLE';
                $stripeModeErrorStatus = $exception->getStatusCode();
            }
        }

        $blockingReasons = array_values(array_unique([
            ...(array) ($authorization['blocking_reasons'] ?? []),
            ...($stripeModeError !== null ? [$stripeModeError] : []),
        ]));
        $authorized = (bool) ($authorization['authorized'] ?? false) && $blockingReasons === [];
        $authorization['blocking_reasons'] = $blockingReasons;
        $authorization['authorized'] = $authorized;
        $authorization['can_pay'] = $authorized;
        $authorization['payment_mode'] = $stripeMode;
        if ($stripeModeError !== null) {
            $authorization['code'] = $stripeModeError;
            $authorization['message'] = 'La configuración de pagos Stripe para el ambiente asignado no está disponible. No se inició ningún cobro; inténtalo más tarde o contacta a soporte.';
        }

        Log::info('Charter payment authorization evaluated against configured Stripe mode.', [
            'flight_request_id' => $reservation->flight_request_id,
            'reservation_id' => $reservation->id,
            'user_id' => $request->user()?->id,
            'financial_environment' => config('financial_environment.environment'),
            'reservation_is_test' => (bool) $reservation->is_test,
            'persisted_operation_id' => $storedStripeOperation?->id,
            'persisted_operation_mode' => $storedStripeOperation?->stripe_mode,
            'persisted_operation_livemode' => $storedStripeOperation?->livemode,
            'persisted_operation_generation' => $storedStripeOperation?->generation,
            'attempted_payment_mode' => $attemptedPaymentMode,
            'selected_secret_variable' => $selectedSecretVariable,
            'selected_secret_type' => $selectedSecretType,
            'configuration_cached' => app()->configurationIsCached(),
            'payment_mode' => $stripeMode,
            'authorized' => $authorized,
            'stripe_configuration_error' => $stripeModeError,
        ]);

        return $this->ok([
            ...$authorization,
            'reservation_id' => $reservation->id,
            'request_id' => $reservation->flight_request_id,
            'aircraft_id' => $reservation->aircraft_id,
        ], $stripeModeError !== null ? ($stripeModeErrorStatus >= 500 ? $stripeModeErrorStatus : 503) : ($authorized ? 200 : 409));
    }

    public function operation(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);
        $operation = Operacion::query()
            ->with(['aeronave', 'sobrecargo', 'timeline'])
            ->where('flight_request_id', $reservation->flight_request_id)
            ->latest('id')
            ->first();

        return $this->ok([
            'reservation_id' => $reservation->id,
            'operation' => $operation,
            'data_available' => $operation !== null,
            'message' => $operation
                ? 'Información operativa actualizada.'
                : 'La información operativa aún no está disponible.',
        ]);
    }

    public function store(Request $request)
    {
        $payload = $request->only(['quote_id', 'flight_request_id']);
        Log::info('Charter reservation create requested', [
            'method' => $request->method(),
            'endpoint' => '/cliente/reservas',
            'correlation_id' => substr((string) $request->header('X-Correlation-ID', ''), 0, 80) ?: null,
            'flight_request_id' => $payload['flight_request_id'] ?? null,
            'quote_id' => $payload['quote_id'] ?? null,
        ]);
        $fallback = 'reservation:'.($payload['flight_request_id'] ?? $payload['quote_id'] ?? 'missing');

        return $this->idempotencyService->replayOrRun(
            $request,
            'reservation.create',
            $fallback,
            $payload,
            fn () => $this->performStore($request),
        );
    }

    private function performStore(Request $request)
    {
        $data = $request->validate([
            'quote_id' => ['nullable', 'exists:quotes,id'],
            'flight_request_id' => ['nullable', 'exists:flight_requests,id'],
        ]);

        abort_if(
            ! ($data['quote_id'] ?? null) && ! ($data['flight_request_id'] ?? null),
            422,
            'Debes enviar quote_id o flight_request_id para crear la reserva.'
        );

        [$reservation, $flightRequest] = DB::transaction(function () use ($data, $request) {
            if ($data['quote_id'] ?? null) {
                $quote = Cotizacion::with('flightRequest')->lockForUpdate()->findOrFail($data['quote_id']);
                $flightRequest = SolicitudVuelo::query()
                    ->with(['matches', 'quotes'])
                    ->lockForUpdate()
                    ->findOrFail($quote->flight_request_id);

                abort_if($quote->flightRequest->client_id !== $request->user()->id, 403, 'No puedes reservar esta cotizacion.');
                abort_if($quote->status !== 'accepted', 409, 'Primero debes aceptar la cotizacion.');

                $existing = Reserva::where('flight_request_id', $flightRequest->id)->lockForUpdate()->first();
                if ($existing) {
                    return [$existing, $flightRequest];
                }

                if ($quote->aircraft_id && ! $flightRequest->is_test) {
                    DB::table('aircraft')
                        ->where('id', $quote->aircraft_id)
                        ->lockForUpdate()
                        ->get();

                    $this->ensureAircraftAvailableForContractEntry((int) $quote->aircraft_id, $flightRequest);
                }

                $reservation = Reserva::firstOrCreate(
                    ['flight_request_id' => $flightRequest->id],
                    [
                        'quote_id' => $quote->id,
                        'client_id' => $request->user()->id,
                        'provider_id' => $quote->provider_id,
                        'aircraft_id' => $quote->aircraft_id,
                        'flight_request_id' => $quote->flight_request_id,
                        'reservation_code' => 'PV-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                        'status' => 'pending_payment',
                        'total_amount' => $quote->total,
                        'currency' => $quote->currency ?? 'USD',
                    ]
                );
                app(\App\Servicios\Pagos\FinancialEnvironmentScopeService::class)->markReservationScope($reservation);

                $flightRequest->update(['status' => 'reserved']);

                return [$reservation, $flightRequest];
            }

            $flightRequest = SolicitudVuelo::with(['matches', 'quotes'])
                ->lockForUpdate()
                ->findOrFail($data['flight_request_id']);

            abort_if($flightRequest->client_id !== $request->user()->id, 403, 'No puedes reservar esta solicitud.');

            $reservation = Reserva::where('flight_request_id', $flightRequest->id)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($reservation) {
                return [$reservation, $flightRequest];
            }

            if (! $reservation) {
                abort_if(
                    ! $flightRequest->assigned_provider_id || ! $flightRequest->assigned_aircraft_id,
                    409,
                    'La solicitud aun no tiene proveedor y aeronave confirmados.'
                );

                $acceptedQuote = $flightRequest->quotes()
                    ->where('status', 'accepted')
                    ->latest('id')
                    ->first();

                $amount = (float) (
                    data_get($flightRequest->pricing_context, 'total_amount')
                    ?? $acceptedQuote?->total
                    ?? $flightRequest->final_price
                    ?? data_get($flightRequest->pricing_context, 'final_price')
                    ?? data_get($flightRequest->pricing_context, 'total')
                    ?? 0
                );

                abort_if($amount <= 0, 422, 'La solicitud no tiene un monto valido para crear la reserva.');

                if (! $flightRequest->is_test) {
                    DB::table('aircraft')
                        ->where('id', (int) $flightRequest->assigned_aircraft_id)
                        ->lockForUpdate()
                        ->get();

                    $this->ensureAircraftAvailableForContractEntry(
                        (int) ($acceptedQuote?->aircraft_id ?? $flightRequest->assigned_aircraft_id),
                        $flightRequest
                    );
                }

                $reservation = Reserva::create([
                    'client_id' => $request->user()->id,
                    'provider_id' => $acceptedQuote?->provider_id ?? $flightRequest->assigned_provider_id,
                    'aircraft_id' => $acceptedQuote?->aircraft_id ?? $flightRequest->assigned_aircraft_id,
                    'flight_request_id' => $flightRequest->id,
                    'quote_id' => $acceptedQuote?->id,
                    'reservation_code' => 'PV-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                    'status' => 'pending_payment',
                    'total_amount' => $amount,
                    'currency' => $acceptedQuote?->currency ?? $flightRequest->currency ?? 'USD',
                ]);
                app(\App\Servicios\Pagos\FinancialEnvironmentScopeService::class)->markReservationScope($reservation);
            }

            if (! $flightRequest->is_test) {
                $this->ensureReservationAircraftAvailabilityForContractStage($reservation, $flightRequest);
            }

            $flightRequest->update([
                'status' => 'reserved',
                'workflow_status' => $flightRequest->workflow_status ?: 'contrato pendiente',
            ]);

            return [$reservation, $flightRequest];
        });

        if (! $reservation->wasRecentlyCreated) {
            return $this->ok(['reservation' => $reservation->load(['quote', 'aircraft', 'contract'])], 201);
        }

        $reservation = $this->commercialSnapshotService->persistIfMissing($reservation);
        $commissionBaseAmount = (float) (data_get($flightRequest->pricing_context, 'flight_cost') ?? $reservation->total_amount);

        if (! $reservation->is_test) {
            Comision::firstOrCreate(
                ['reservation_id' => $reservation->id],
                [
                    'provider_id' => $reservation->provider_id,
                    'platform_fee' => round($commissionBaseAmount * 0.10, 2),
                    'provider_amount' => round($commissionBaseAmount * 0.90, 2),
                    'status' => 'held',
                ]
            );
        }
        $this->buildReservationContract($reservation);
        $this->writeAudit($request, 'create', 'reservations', 'Reserva creada o recuperada para el flujo del cliente.');

        return $this->ok(['reservation' => $reservation->load(['quote', 'aircraft', 'contract'])], 201);
    }

    private function normalizeStripePendingReservationState(Reserva $reservation): Reserva
    {
        $latestPayment = $reservation->payments->sortByDesc('id')->first();
        $flightRequest = $reservation->flightRequest;

        if (! $latestPayment || ! $flightRequest) {
            return $reservation;
        }

        $paymentStatus = strtolower(trim((string) $latestPayment->status));
        $provider = strtolower(trim((string) $latestPayment->provider));
        $hasPaidSignal = ! empty($latestPayment->paid_at)
            && $provider === 'stripe'
            && in_array($paymentStatus, ['pending', 'processing', ''], true);

        if (! $hasPaidSignal) {
            return $reservation;
        }

        DB::transaction(function () use ($reservation, $flightRequest, $latestPayment) {
            $flightRequest->forceFill([
                'payment_status' => 'paid',
                'payment_method' => trim((string) $flightRequest->payment_method) !== '' ? $flightRequest->payment_method : 'stripe_checkout',
                'workflow_status' => 'vuelo confirmado',
                'status' => 'reserved',
                'updated_at' => now(),
            ])->save();

            $reservation->forceFill([
                'status' => 'confirmed',
                'confirmed_at' => $reservation->confirmed_at ?: $latestPayment->paid_at ?: now(),
                'updated_at' => now(),
            ])->save();

            $latestPayment->forceFill([
                'status' => 'paid',
                'failure_reason' => null,
                'updated_at' => now(),
            ])->save();

            $this->aircraftAvailabilityService->blockAircraftForPaidReservation($reservation->fresh(['flightRequest.legs', 'legs']));
            $this->flightMembershipService->consumeBenefitsForReservation($reservation->fresh(['quote.flightRequest', 'quote.aircraft', 'client']));
        });

        return $reservation->fresh(['quote', 'aircraft', 'provider.user', 'flightRequest', 'payments']);
    }

    private function paymentAvailabilityMessage(string $invalidReason, bool $canPay): string
    {
        if ($canPay) {
            return 'La reserva puede continuar al checkout.';
        }

        return match ($invalidReason) {
            'hold_expired' => 'La retencion vencio. Estamos verificando nuevamente la disponibilidad de la aeronave.',
            'hold_released' => 'La retencion ya fue liberada y necesitamos validar una nueva disponibilidad.',
            'hold_not_found' => 'No encontramos una retencion valida asociada a esta reserva.',
            'hold_dates_missing', 'reservation_missing_schedule' => 'No se encontro una fecha y hora confirmadas para esta reserva.',
            'hold_dates_mismatch' => 'La ventana de la retencion no coincide con la reserva actual.',
            'hold_aircraft_mismatch' => 'La retencion encontrada pertenece a otra aeronave.',
            'hold_reservation_mismatch' => 'La retencion encontrada no coincide con esta reserva.',
            'hold_quote_mismatch' => 'La retencion encontrada no coincide con la cotizacion aceptada.',
            'aircraft_booked_by_other_reservation' => 'La aeronave ya fue reservada para ese horario. Selecciona otra opcion.',
            'invalid_timezone' => 'No fue posible validar la zona horaria de esta reserva.',
            default => 'No fue posible validar la disponibilidad actual de la aeronave.',
        };
    }

    private function appendReservationStripeState(Reserva $reservation): Reserva
    {
        $flightRequest = $reservation->flightRequest;
        $latestPayment = $reservation->payments->sortByDesc('id')->first();
        $paymentStatus = $flightRequest?->payment_status
            ?: ($latestPayment?->status ?: null);

        $reservation->setAttribute('payment_status', $paymentStatus);
        $reservation->setAttribute('booking_status', $reservation->status === 'confirmed' ? 'confirmed' : $reservation->status);
        $reservation->setAttribute('stripe_checkout_session_id', $flightRequest?->stripe_checkout_session_id ?: $latestPayment?->stripe_checkout_session_id);
        $reservation->setAttribute('stripe_payment_intent_id', $flightRequest?->stripe_payment_intent_id ?: $latestPayment?->stripe_payment_intent_id);

        return $reservation;
    }

    private function ensureReservationAircraftAvailability(int $aircraftId, ?SolicitudVuelo $flightRequest): void
    {
        if ($aircraftId <= 0 || ! $flightRequest) {
            return;
        }

        [$requestedStart, $requestedEnd] = $this->aircraftAvailabilityService->resolveFlightRequestWindow($flightRequest);

        if (! $this->aircraftAvailabilityService->aircraftHasConflict($aircraftId, $requestedStart, $requestedEnd)) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'success' => false,
            'code' => 'AIRCRAFT_NOT_AVAILABLE',
            'message' => 'Esta aeronave ya no está disponible para el horario seleccionado.',
        ], 409));
    }

    private function ensureAircraftAvailableForContractEntry(int $aircraftId, ?SolicitudVuelo $flightRequest): void
    {
        if ($aircraftId <= 0 || ! $flightRequest) {
            return;
        }

        [$requestedStart, $requestedEnd] = $this->aircraftAvailabilityService->resolveOperationalFlightRequestWindow(
            $flightRequest
        );

        $conflictingBlock = $this->aircraftAvailabilityService->findConflictingAvailabilityBlock(
            aircraftId: $aircraftId,
            requestedStart: $requestedStart,
            requestedEnd: $requestedEnd,
        );

        if (! $conflictingBlock) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'success' => false,
            'code' => 'AIRCRAFT_ALREADY_RESERVED',
            'message' => 'Esta aeronave acaba de ser reservada para ese horario.',
            'conflicting_reservation_id' => $conflictingBlock->reservation_id,
            'conflicting_block_id' => $conflictingBlock->id,
            'aircraft_id' => $aircraftId,
        ], 409));
    }

    private function ensureReservationAircraftAvailabilityForContractStage(
        Reserva $reservation,
        ?SolicitudVuelo $flightRequest
    ): void {
        if ($this->reservationHasLockedContractFlow($reservation, $flightRequest) && ! $this->reservationHasOwnOperationalBlock($reservation)) {
            return;
        }

        $this->lockReservationAircraftForContract($reservation);
    }

    private function ensureContractFlowAvailability(Reserva $reservation): void
    {
        $reservation->loadMissing(['contract', 'flightRequest']);

        if (
            $this->reservationHasLockedContractFlow($reservation, $reservation->flightRequest)
            && ! $this->reservationHasOwnOperationalBlock($reservation)
        ) {
            return;
        }

        $this->lockReservationAircraftForContract($reservation);
    }

    private function reservationHasLockedContractFlow(
        Reserva $reservation,
        ?SolicitudVuelo $flightRequest = null
    ): bool {
        $contract = $reservation->relationLoaded('contract') ? $reservation->contract : $reservation->contract()->first();
        $normalizedContractStatus = strtolower(trim((string) ($contract?->status ?? '')));
        $normalizedDocuSignStatus = strtolower(trim((string) ($contract?->docusign_status ?? '')));
        $normalizedWorkflowStatus = strtolower(trim((string) ($flightRequest?->workflow_status ?? $reservation->flightRequest?->workflow_status ?? '')));

        if (in_array($normalizedContractStatus, ['generated', 'sent', 'completed', 'signed'], true)) {
            return true;
        }

        if (in_array($normalizedDocuSignStatus, ['sent', 'completed'], true)) {
            return true;
        }

        return in_array($normalizedWorkflowStatus, [
            'contract_pending',
            'contrato pendiente',
            'in_contract',
            'en contrato',
            'firma pendiente',
            'contract_signed',
            'contrato firmado',
            'payment_pending',
            'payment_confirmed',
            'flight_confirmed',
            'tracking_live',
            'completed',
        ], true);
    }

    private function reservationHasOwnOperationalBlock(Reserva $reservation): bool
    {
        $reservation->loadMissing('aircraftAvailabilityBlock');
        $block = $reservation->aircraftAvailabilityBlock;
        if (! $block) {
            return false;
        }

        return in_array(strtolower(trim((string) ($block->status ?? ''))), ['held', 'active', 'booked'], true);
    }

    private function lockReservationAircraftForContract(Reserva $reservation): void
    {
        try {
            $this->aircraftAvailabilityService->lockAircraftForContractPending($reservation);
        } catch (RuntimeException $exception) {
            $this->throwAircraftAlreadyReservedConflict($reservation, $exception);
        }
    }

    private function throwAircraftAlreadyReservedConflict(Reserva $reservation, RuntimeException $exception): never
    {
        $reservation->loadMissing(['flightRequest', 'aircraft']);
        [$requestedStart, $requestedEnd] = $this->aircraftAvailabilityService->resolveContractReservationWindow(
            $reservation,
            $reservation->aircraft
        );
        $conflictingBlock = $this->aircraftAvailabilityService->findConflictingAvailabilityBlock(
            aircraftId: (int) $reservation->aircraft_id,
            requestedStart: $requestedStart,
            requestedEnd: $requestedEnd,
            ignoreReservationId: $reservation->id,
            ignoreBlockIds: [],
            ignoreQuoteId: $reservation->quote_id ? (int) $reservation->quote_id : null,
        );

        throw new HttpResponseException(response()->json([
            'success' => false,
            'code' => 'AIRCRAFT_ALREADY_RESERVED',
            'message' => 'Esta aeronave acaba de ser reservada para ese horario.',
            'conflicting_reservation_id' => $conflictingBlock?->reservation_id,
            'conflicting_block_id' => $conflictingBlock?->id,
            'aircraft_id' => $reservation->aircraft_id,
            'registration' => $reservation->aircraft?->registration,
            'detail' => $exception->getMessage(),
        ], 409));
    }

    public function showContract(Request $request, mixed $reservation, DocuSignServicio $docuSignServicio)
    {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);

        return $this->ok([
            'contract' => $this->buildReservationContract($reservation)->fresh(),
            'reservation' => $reservation->load([
                'quote', 'aircraft', 'provider', 'legs.originAirport', 'legs.destinationAirport',
                'flightRequest.legs.originAirport', 'flightRequest.legs.destinationAirport',
            ]),
            'docusign_enabled' => $docuSignServicio->estaConfigurado(),
        ]);
    }

    public function downloadContractPdf(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);

        $contract = $this->buildReservationContract($reservation)->fresh();
        $fileName = ($contract->contract_code ?: 'contrato-'.$reservation->id).'.pdf';
        if (filled($contract->signed_pdf_path) && app(ContratoPdfServicio::class)->existe($contract->signed_pdf_path)) {
            $path = $contract->signed_pdf_path;
        } elseif ($contract->completed_at || strtolower((string) $contract->docusign_status) === 'completed') {
            return response()->json([
                'success' => false,
                'code' => 'SIGNED_CONTRACT_PDF_UNAVAILABLE',
                'message' => 'La firma está verificada, pero su PDF firmado aún no está disponible.',
            ], 409);
        } else {
            $result = $this->ensureCurrentCharterPdf($reservation, $contract, app(ContratoPdfServicio::class));
            if (isset($result['error'])) {
                return response()->json([
                    'success' => false,
                    'code' => $result['error'],
                    'message' => $result['message'],
                ], 409);
            }
            $path = $result['path'];
        }

        $diskName = app(ContratoPdfServicio::class)->diskForExistingPath($path);

        return Storage::disk($diskName)->download($path, $fileName, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function generateContract(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);
        if ($reservation->is_test) {
            if (app(\App\Servicios\Pagos\CharterTestOperationScopeService::class)->mode() === 'test') {
                app(\App\Servicios\Pagos\CharterTestOperationScopeService::class)->assertAuthorized($request->user());
                return $this->idempotencyService->replayOrRun(
                    $request,
                    'charter.test-contract.generate',
                    'test-contract:'.$reservation->id,
                    ['reservation_id' => $reservation->id, 'synthetic' => true],
                    function () use ($request, $reservation) {
                        $contract = $this->buildReservationContract($reservation);
                        $this->writeAudit($request, 'generate_test', 'reservation_contracts',
                            'Registro contractual Charter TEST sintético; sin validez comercial ni envelope DocuSign.');

                        return $this->ok(['contract' => $contract->fresh(), 'reservation' => $reservation->fresh()]);
                    },
                );
            }
            app(\App\Servicios\Pagos\FinancialEnvironmentIdentityResolver::class)->assertDemoIdentity();
            $data = $request->validate(['accept_demo_terms' => ['required', 'accepted']]);

            return $this->idempotencyService->replayOrRun(
                $request,
                'charter.test-contract.accept',
                'test-contract:'.$reservation->id,
                ['reservation_id' => $reservation->id, 'accept_test_terms' => (bool) ($data['accept_test_terms'] ?? $data['accept_demo_terms'] ?? false)],
                function () use ($request, $reservation) {
                    $contract = $this->acceptSyntheticDemoContract($reservation, (int) $request->user()->id);
                    $this->writeAudit($request, 'accept_test', 'reservation_contracts',
                        'Contrato sintético Charter TEST aceptado; no tiene validez comercial.');

                    return $this->ok(['contract' => $contract, 'reservation' => $reservation->fresh()]);
                },
            );
        }
        $this->ensureContractFlowAvailability($reservation);

        return $this->idempotencyService->replayOrRun(
            $request,
            'contract.regenerate',
            'contract:'.$reservation->id,
            ['reservation_id' => $reservation->id, 'regenerate' => true],
            function () use ($request, $reservation) {
                $contract = $this->buildReservationContract($reservation, true);
                $this->writeAudit($request, 'generate', 'reservation_contracts', 'Contrato de reserva regenerado desde snapshot comercial.');

                return $this->ok([
                    'contract' => $contract->fresh(),
                    'reservation' => $reservation->fresh(),
                ]);
            },
        );
    }

    private function acceptSyntheticDemoContract(Reserva $reservation, int $clientId): ContratoReserva
    {
        return DB::transaction(function () use ($reservation, $clientId): ContratoReserva {
            $locked = Reserva::query()->whereKey($reservation->id)->where('client_id', $clientId)->lockForUpdate()->firstOrFail();
            abort_unless($locked->is_test && $locked->flightRequest?->is_test === true,
                409, 'CHARTER_DEMO_SYNTHETIC_SCOPE_MISMATCH');
            $this->commercialSnapshotService->persistIfMissing($locked);
            $existing = $locked->contract()->lockForUpdate()->first();
            if ($existing && $existing->is_test && $existing->completed_at && blank($existing->docusign_envelope_id)) {
                return $existing;
            }
            abort_if($existing && filled($existing->docusign_envelope_id), 409, 'CHARTER_DEMO_REAL_ENVELOPE_FORBIDDEN');

            $snapshot = [...(array) $locked->commercial_snapshot,
                'commercial_snapshot_hash' => (string) $locked->commercial_snapshot_hash,
                    'demo_contract' => ['synthetic' => true, 'commercially_valid' => false,
                    'accepted_by_user_id' => $clientId, 'accepted_at' => now()->toIso8601String()],
            ];
            $attributes = [
                'contract_code' => $existing?->contract_code ?: 'DEMO-CTR-'.$locked->id,
                'status' => 'completed', 'terms_snapshot' => $snapshot,
                'docusign_envelope_id' => null, 'docusign_status' => 'completed',
                'signed_by_user_id' => $clientId, 'client_user_id' => $clientId,
                'signer_name' => (string) ($locked->client?->name ?? 'Synthetic DEMO client'),
                'signer_email' => (string) ($locked->client?->email ?? 'demo-client@example.invalid'),
                'generated_at' => now(), 'signed_at' => now(), 'completed_at' => now(),
            ];
            if ($existing) {
                $existing->forceFill($attributes)->save();
                $contract = $existing->fresh();
            } else {
                $contract = $locked->contract()->create($attributes);
                $contract->forceFill(['is_test' => true])->save();
            }

            return $contract;
        }, 3);
    }

    public function showContractStatusById(
        Request $request,
        ContratoReserva $contract,
        DocuSignServicio $docuSignServicio,
        ContratoPdfServicio $contratoPdfServicio,
        ContratoReservaServicio $contratoReservaServicio,
    ) {
        $contract->loadMissing(['reservation.client', 'reservation.aircraft', 'reservation.provider', 'reservation.payments']);
        abort_if(! $contract->reservation, 404, 'Contrato sin reserva asociada.');
        $this->authorizeReservationClient($request, $contract->reservation);

        $this->syncContractWithDocuSign(
            $contract,
            $docuSignServicio,
            $contratoPdfServicio,
            $contratoReservaServicio,
        );

        $contract = $contract->fresh();
        $latestPayment = $contract->reservation->payments->sortByDesc('id')->first();
        $normalizedUiStatus = $this->normalizeContractUiStatus($contract);
        $isSigned = $normalizedUiStatus === 'completed';
        $signedPdfUrl = filled($contract->signed_pdf_path)
            ? route('cliente.contratos.pdf-firmado', ['contract' => $contract->id])
            : null;
        $nextAction = match (true) {
            $normalizedUiStatus === 'completed' && $latestPayment?->status !== 'paid' => 'pay',
            $normalizedUiStatus === 'sent' => 'wait_signature',
            $normalizedUiStatus === 'generated' => 'sign',
            in_array($normalizedUiStatus, ['declined', 'voided', 'error'], true) => 'contact_support',
            default => 'none',
        };

        return $this->ok([
            'contract' => $contract,
            'reservation' => $contract->reservation->fresh(['aircraft', 'provider', 'payments', 'contract']),
            'payment_order' => $latestPayment,
            'frontend_state' => [
                'contract_id' => $contract->id,
                'ui_status' => $normalizedUiStatus,
                'ready_for_payment' => $isSigned,
                'signed_pdf_url' => $signedPdfUrl,
                'signing_url' => null,
                'next_action' => $nextAction,
                'status_message' => $this->buildContractStatusMessage($normalizedUiStatus, $latestPayment?->status),
            ],
            'status_summary' => [
                'contract_status' => $contract->status,
                'docusign_status' => $contract->docusign_status,
                'is_signed' => $isSigned,
                'payment_enabled' => $isSigned,
                'has_embedded_envelope' => filled($contract->docusign_envelope_id),
                'has_signed_pdf' => filled($contract->signed_pdf_path),
                'payment_status' => $latestPayment?->status,
            ],
        ]);
    }

    private function syncContractWithDocuSign(
        ContratoReserva $contract,
        DocuSignServicio $docuSignServicio,
        ContratoPdfServicio $contratoPdfServicio,
        ContratoReservaServicio $contratoReservaServicio,
    ): void {
        $contract->loadMissing(['reservation.client', 'reservation.flightRequest', 'reservation.payments']);

        if (! $contract->reservation || blank($contract->docusign_envelope_id) || ! $docuSignServicio->estaConfigurado()) {
            return;
        }

        $currentDocuSignStatus = strtolower(trim((string) ($contract->docusign_status ?? '')));
        $currentContractStatus = strtolower(trim((string) ($contract->status ?? '')));

        if (in_array($currentDocuSignStatus, ['completed', 'declined', 'voided', 'error'], true) &&
            in_array($currentContractStatus, ['completed', 'signed'], true)
            && filled($contract->signed_pdf_path)) {
            return;
        }

        try {
            $envelopeId = (string) $contract->docusign_envelope_id;
            $remoteStatus = $docuSignServicio->obtenerEstadoEnvelope($envelopeId);
            if ($remoteStatus !== 'completed') {
                DB::transaction(function () use ($contract, $envelopeId, $remoteStatus, $currentDocuSignStatus): void {
                    $reservation = Reserva::query()->whereKey($contract->reservation_id)->lockForUpdate()->first();
                    $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->first();
                    if (! $reservation || ! $locked || ! hash_equals((string) $locked->docusign_envelope_id, $envelopeId)) return;
                    $incoming = strtolower(trim((string) $remoteStatus));
                    if ($incoming === '' || $locked->completed_at || strtolower((string) $locked->docusign_status) === 'completed') return;
                    if ($this->isContractStatusRegression(strtolower((string) $locked->docusign_status), $incoming)) return;
                    $locked->update(['docusign_status' => $incoming]);
                }, 3);
                return;
            }

            if (filled($contract->signed_pdf_path) && $currentContractStatus === 'completed') {
                return;
            }

            $verified = filled($contract->signer_email) && filled($contract->client_user_id)
                && $docuSignServicio->verificarEnvelopeCompletado(
                $envelopeId,
                (string) $contract->signer_email,
                (string) $contract->client_user_id,
            );
            if (! $verified) {
                $contratoReservaServicio->registrarInconsistenciaDocuSign($contract,
                    'contract_docusign_signer_verification_failed', [
                        'source' => 'status_poll',
                        'expected_signer_email_hash' => hash('sha256', strtolower((string) $contract->signer_email)),
                    ]);
                return;
            }

            $signedPdfPath = $contract->signed_pdf_path;
            if (blank($signedPdfPath)) {
                try {
                    $signedPdf = $docuSignServicio->descargarPdfCombinado($envelopeId);
                    if (! str_starts_with($signedPdf, '%PDF-')) throw new RuntimeException('DocuSign devolvió un documento que no es PDF.');
                    $signedPdfPath = $contratoPdfServicio->guardarPdfFirmado(
                        (int) $contract->reservation_id, $envelopeId, $signedPdf
                    );
                } catch (Throwable $pdfException) {
                    $signedPdfPath = null;
                    Log::warning('La firma DocuSign fue verificada pero el PDF firmado aún no está disponible.', [
                        'contract_id' => $contract->id, 'envelope_id' => $envelopeId,
                        'message' => $pdfException->getMessage(),
                    ]);
                }
            }

            $termsSnapshot = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
            $termsSnapshot['docusign'] = [
                'completed_via' => 'status_poll',
                'status' => 'completed',
                'completed_at' => now()->toIso8601String(),
                'signed_pdf_status' => filled($signedPdfPath) ? 'available' : 'pending_retrieval',
            ];

            $contratoReservaServicio->registrarFirma(
                $contract->reservation,
                $contract,
                $contract->reservation->client,
                $termsSnapshot,
                $signedPdfPath,
                'completed',
                $envelopeId,
            );
        } catch (Throwable $exception) {
            Log::warning('No fue posible reconciliar el contrato con DocuSign al consultar estado.', [
                'contract_id' => $contract->id,
                'envelope_id' => $contract->docusign_envelope_id,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function isContractStatusRegression(string $current, string $incoming): bool
    {
        $rank = ['draft' => 0, 'created' => 1, 'sent' => 2, 'delivered' => 3,
            'signed' => 4, 'declined' => 4, 'voided' => 4, 'expired' => 4, 'error' => 4, 'completed' => 5];
        if ($current === 'completed') return $incoming !== 'completed';
        return isset($rank[$current], $rank[$incoming]) && $rank[$incoming] < $rank[$current];
    }

    public function downloadSignedContractPdf(Request $request, ContratoReserva $contract, ContratoPdfServicio $pdfService)
    {
        $contract->loadMissing(['reservation']);
        abort_if(! $contract->reservation, 404, 'Contrato sin reserva asociada.');
        $this->authorizeReservationClient($request, $contract->reservation);
        abort_if(blank($contract->signed_pdf_path), 404, 'El contrato aun no tiene un PDF firmado disponible.');

        abort_unless($pdfService->existe($contract->signed_pdf_path), 404, 'El PDF firmado no está disponible.');
        $diskName = $pdfService->diskForExistingPath($contract->signed_pdf_path);
        return Storage::disk($diskName)->download(
            $contract->signed_pdf_path,
            ($contract->contract_code ?: 'contrato-firmado-'.$contract->id).'.pdf',
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']
        );
    }

    private function normalizeContractUiStatus(ContratoReserva $contract): string
    {
        $docusignStatus = strtolower(trim((string) ($contract->docusign_status ?? '')));
        $contractStatus = strtolower(trim((string) ($contract->status ?? '')));

        if (in_array($docusignStatus, ['completed', 'declined', 'voided', 'error', 'sent'], true)) {
            return $docusignStatus;
        }

        if (in_array($contractStatus, ['completed', 'sent', 'generated'], true)) {
            return $contractStatus;
        }

        return 'generated';
    }

    private function buildContractStatusMessage(string $uiStatus, ?string $paymentStatus): string
    {
        return match ($uiStatus) {
            'generated' => 'El contrato ya existe y esta listo para firma.',
            'sent' => 'El contrato fue enviado a DocuSign y esta pendiente de firma.',
            'completed' => $paymentStatus === 'paid'
                ? 'El contrato ya fue firmado y el pago ya fue confirmado.'
                : 'El contrato ya fue completado. Ya puedes continuar con el pago.',
            'declined' => 'La firma del contrato fue rechazada por el cliente.',
            'voided' => 'El sobre de DocuSign fue cancelado o invalidado.',
            'error' => 'Ocurrio un error con la firma del contrato. Se requiere revision.',
            default => 'Estado de contrato disponible.',
        };
    }

    public function startEmbeddedSigning(
        Request $request,
        mixed $reservation,
        DocuSignServicio $docuSignServicio,
        ContratoPdfServicio $contratoPdfServicio,
    ) {
        $reservation = Reserva::query()->findOrFail($this->normalizeReservationIdentifier($reservation));
        $this->authorizeReservationClient($request, $reservation);
        abort_if($reservation->is_test, 409, 'CHARTER_TEST_REAL_DOCUSIGN_FORBIDDEN');

        return $this->performEmbeddedSigning($request, $reservation, $docuSignServicio, $contratoPdfServicio);
    }

    private function performEmbeddedSigning(
        Request $request,
        mixed $reservation,
        DocuSignServicio $docuSignServicio,
        ContratoPdfServicio $contratoPdfServicio,
    ) {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);
        abort_if($reservation->is_test, 409, 'CHARTER_TEST_REAL_DOCUSIGN_FORBIDDEN');

        $requestStartedAt = microtime(true);
        Log::info('DOCUSIGN 1 - Inicio endpoint', [
            'method' => $request->method(),
            'endpoint' => '/cliente/reservas/{reservation}/contrato/docusign',
            'correlation_id' => substr((string) $request->header('X-Correlation-ID', ''), 0, 80) ?: null,
            'reservation_id' => $reservation->id,
            'flight_request_id' => $reservation->flight_request_id,
            'user_id' => $request->user()?->id,
            'has_full_contract_html' => $request->filled('full_contract_html'),
            'has_document_html' => $request->filled('document_html'),
            'has_contract_html' => $request->filled('contract_html'),
            'has_source_contract_path' => $request->filled('source_contract_path'),
        ]);

        $data = $request->validate([
            'contract_snapshot' => ['prohibited'],
            'contract_html' => ['prohibited'],
            'contract_markup' => ['prohibited'],
            'document_html' => ['prohibited'],
            'full_contract_html' => ['prohibited'],
            'contract_plain_text' => ['prohibited'],
            'full_contract_text' => ['prohibited'],
            'source_contract_path' => ['prohibited'],
            'document_source' => ['nullable', 'string', 'max:120'],
            'return_url' => ['nullable', 'string', 'max:1000'],
            'callback_url' => ['nullable', 'string', 'max:1000'],
            'return_path' => ['nullable', 'string', 'max:255'],
            'regenerate' => ['nullable', 'boolean'],
        ]);

        $shouldRegenerate = (bool) ($data['regenerate'] ?? false);
        $existing = $reservation->contract()->lockForUpdate()->first();
        $status = strtolower(trim((string) $existing?->docusign_status));
        $envelopeId = trim((string) $existing?->docusign_envelope_id);
        $replacementStage = (string) data_get($existing?->terms_snapshot, 'docusign.replacement_operation.stage', '');
        // A retry after DocuSign confirmed the old envelope was voided may safely
        // resume creation of the replacement. The operation is already recorded
        // against this reservation and the ordinary envelope creation lock below
        // makes the retry idempotent.
        if ($replacementStage === 'auto_cancelled_pending_new_envelope') {
            $request->attributes->set('charter_envelope_replacement_resume', true);
        }
        if (! $request->attributes->get('charter_envelope_replacement_resume', false)
            && in_array($replacementStage, [
            'inspecting', 'voiding', 'partial_review_required', 'inspection_failed', 'void_failed',
            'blocked_local_document_integrity', 'cancelled_pending_new_envelope', 'new_envelope_failed',
            ], true)) {
            return response()->json([
                'success' => false,
                'code' => 'CONTRACT_ENVELOPE_REPLACEMENT_IN_PROGRESS',
                'message' => 'Un administrador está revisando el envelope. Intenta firmar nuevamente cuando termine la revisión.',
            ], 409);
        }
        if (! $docuSignServicio->estaConfigurado()) {
            return response()->json([
                'success' => false,
                'message' => $docuSignServicio->buildConfigurationErrorMessage(),
                'docusign_debug' => $docuSignServicio->configurationDiagnostics(),
            ], 422);
        }
        if ($existing && ($status === 'completed' || $existing->completed_at)) {
            return response()->json([
                'success' => false,
                'code' => 'CONTRACT_ALREADY_COMPLETED',
                'message' => 'El contrato ya fue completado y no puede generar otro envelope.',
                'contract' => $existing,
            ], 422);
        }
        if ($envelopeId !== '' && in_array($status, ['voided', 'expired', 'error', 'declined'], true) && ! $shouldRegenerate) {
            return response()->json([
                'success' => false,
                'code' => 'CONTRACT_REGENERATION_REQUIRED',
                'message' => 'El envelope anterior ya no es vigente; solicita una regeneración explícita.',
            ], 422);
        }
        if ($envelopeId !== '' && in_array($status, ['created', 'sent', 'delivered', 'signing'], true)) {
            $automaticReplacement = $this->replaceUnsignedLegacyCharterEnvelope(
                $request, $reservation, $existing, $envelopeId, $docuSignServicio, $contratoPdfServicio,
            );
            if ($automaticReplacement instanceof \Illuminate\Http\JsonResponse) {
                return $automaticReplacement;
            }
            $existing = $reservation->fresh(['contract'])->contract;
            $status = strtolower(trim((string) $existing?->docusign_status));
            $envelopeId = trim((string) $existing?->docusign_envelope_id);
            if ($envelopeId !== '' && in_array($status, ['created', 'sent', 'delivered', 'signing'], true)) {
                try {
                    $returnUrl = $this->resolveDocuSignReturnUrl($docuSignServicio, (int) $existing->id, (int) $reservation->id, $data);
                    $signingUrl = $docuSignServicio->crearRecipientView(
                        $envelopeId, (string) $existing->signer_name, (string) $existing->signer_email,
                        (string) $existing->client_user_id, $returnUrl,
                    );
                } catch (RuntimeException $exception) {
                    return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
                }

                return $this->ok([
                    'contract' => $existing,
                    'reservation' => $reservation->fresh(['contract']),
                    'envelope_id' => $envelopeId,
                    'signing_url' => $signingUrl,
                    'recipient_view_url' => $signingUrl,
                    'embedded_signing_url' => $signingUrl,
                ]);
            }
        }
        $this->ensureContractFlowAvailability($reservation);
        $contract = $this->buildReservationContract($reservation, $shouldRegenerate);
        $currentPdf = $this->ensureCurrentCharterPdf($reservation, $contract, $contratoPdfServicio);
        if (isset($currentPdf['error'])) {
            return response()->json([
                'success' => false,
                'code' => $currentPdf['error'],
                'message' => $currentPdf['message'],
            ], 409);
        }
        $contract = $contract->fresh();
        $termsSnapshot = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];

        $fullContractHtml = '';
        $htmlContainsSignatureAnchor = $fullContractHtml !== ''
            ? Str::contains($fullContractHtml, '/sig_cliente/')
            : null;
        if ($fullContractHtml !== '') {
            $termsSnapshot['full_contract_html_checksum'] = sha1($fullContractHtml);
            $termsSnapshot['full_contract_html_length'] = strlen($fullContractHtml);
        }

        Log::info('DOCUSIGN 2 - HTML resuelto', [
            'reservation_id' => $reservation->id,
            'regenerate_requested' => $shouldRegenerate,
            'html_length' => strlen($fullContractHtml),
            'html_contains_signature_anchor' => $htmlContainsSignatureAnchor,
            'using_source_contract_path' => false,
            'elapsed_ms' => (int) round((microtime(true) - $requestStartedAt) * 1000),
        ]);

        if ($fullContractHtml !== '' && $htmlContainsSignatureAnchor === false) {
            Log::warning('DOCUSIGN 2.1 - HTML sin anchor de firma', [
                'reservation_id' => $reservation->id,
                'regenerate_requested' => $shouldRegenerate,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'El HTML final del contrato no contiene el anchor /sig_cliente/ requerido para DocuSign.',
                'docusign_debug' => [
                    'reservation_id' => $reservation->id,
                    'regenerate_requested' => $shouldRegenerate,
                    'html_contains_signature_anchor' => false,
                    'reused_existing_pdf' => false,
                ],
            ], 422);
        }

        $fullContractText = $this->resolvePreferredContractText($data, $termsSnapshot);
        if ($fullContractText !== '') {
            $termsSnapshot['full_contract_text'] = $fullContractText;
        }

        if (filled($data['source_contract_path'] ?? null)) {
            $termsSnapshot['source_contract_path'] = (string) $data['source_contract_path'];
        }

        if (filled($data['document_source'] ?? null)) {
            $termsSnapshot['document_source'] = (string) $data['document_source'];
        }

        $contract->update([
            'terms_snapshot' => $termsSnapshot,
            'signer_name' => $reservation->client?->name,
            'signer_email' => $reservation->client?->email,
            'client_user_id' => $contract->client_user_id ?: 'client_'.$reservation->id.'_'.Str::lower(Str::random(8)),
        ]);
        $contract = $contract->fresh();

        abort_if(
            blank($contract->signer_name) || blank($contract->signer_email),
            422,
            'La reserva no tiene un nombre y correo de cliente validos para firmar.'
        );

        $existingPdfPath = (string) ($contract->contract_pdf_path ?? '');
        $canReuseExistingPdf = $existingPdfPath !== ''
            && $this->contractPdfIsCurrent($contract, $contratoPdfServicio);

        $pdfRelativePath = $canReuseExistingPdf
            ? $existingPdfPath
            : (
                $fullContractHtml !== ''
                    ? $contratoPdfServicio->guardarContratoReservaDesdeHtml(
                        (string) $contract->contract_code,
                        (int) $reservation->id,
                        $fullContractHtml
                    )
                    : $contratoPdfServicio->guardarContratoReserva(
                        (string) $contract->contract_code,
                        (int) $reservation->id,
                        $this->buildContractPdfPayload($reservation, $contract)
                    )
            );

        $pdfAbsolutePath = $contratoPdfServicio->rutaAbsolutaContratoReserva($pdfRelativePath);
        try {
            $pdfSizeBytes = is_file($pdfAbsolutePath) ? filesize($pdfAbsolutePath) : null;
            $pdfSha256 = is_file($pdfAbsolutePath) ? hash_file('sha256', $pdfAbsolutePath) : null;
            $pdfContainsSignatureAnchor = data_get($termsSnapshot, 'contract_document.signature_anchor') === '/sig_cliente/';
        } finally {
            $contratoPdfServicio->limpiarRutaAbsoluta($pdfAbsolutePath);
        }
        $docusignDebug = [
            'reservation_id' => $reservation->id,
            'regenerate_requested' => $shouldRegenerate,
            'reused_existing_pdf' => $canReuseExistingPdf,
            'previous_contract_pdf_path' => $existingPdfPath !== '' ? $existingPdfPath : null,
            'new_contract_pdf_path' => $pdfRelativePath,
            'pdf_size_bytes' => $pdfSizeBytes,
            'pdf_sha256' => $pdfSha256,
            'html_contains_signature_anchor' => $htmlContainsSignatureAnchor,
            'pdf_contains_signature_anchor' => $pdfContainsSignatureAnchor,
        ];

        Log::info('DOCUSIGN 2.5 - PDF listo', [
            'reservation_id' => $reservation->id,
            'regenerate_requested' => $shouldRegenerate,
            'reused_existing_pdf' => $canReuseExistingPdf,
            'previous_contract_pdf_path' => $existingPdfPath !== '' ? $existingPdfPath : null,
            'new_contract_pdf_path' => $pdfRelativePath,
            'pdf_size_bytes' => $pdfSizeBytes,
            'pdf_sha256' => $pdfSha256,
            'html_contains_signature_anchor' => $htmlContainsSignatureAnchor,
            'pdf_contains_signature_anchor' => $pdfContainsSignatureAnchor,
            'elapsed_ms' => (int) round((microtime(true) - $requestStartedAt) * 1000),
        ]);

        if ($canReuseExistingPdf && $pdfContainsSignatureAnchor === false) {
            Log::warning('DOCUSIGN 2.6 - PDF reutilizado sin anchor visible', [
                'reservation_id' => $reservation->id,
                'regenerate_requested' => $shouldRegenerate,
                'reused_existing_pdf' => true,
                'previous_contract_pdf_path' => $existingPdfPath,
                'new_contract_pdf_path' => $pdfRelativePath,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'El PDF reutilizado no contiene un anchor /sig_cliente/ verificable para DocuSign.',
                'docusign_debug' => $docusignDebug,
            ], 422);
        }

        if (! is_string($pdfSha256) || ! preg_match('/^[a-f0-9]{64}$/', $pdfSha256)
            || ! hash_equals((string) data_get($termsSnapshot, 'contract_document.pdf_sha256'), $pdfSha256)) {
            return response()->json([
                'success' => false,
                'code' => 'CONTRACT_PDF_INTEGRITY_CHECK_FAILED',
                'message' => 'El PDF del contrato cambió o no se pudo verificar antes de preparar DocuSign.',
            ], 409);
        }

        if (! $canReuseExistingPdf && $fullContractHtml !== '' && $pdfContainsSignatureAnchor === false) {
            Log::warning('DOCUSIGN 2.7 - PDF regenerado sin anchor visible en binario', [
                'reservation_id' => $reservation->id,
                'regenerate_requested' => $shouldRegenerate,
                'new_contract_pdf_path' => $pdfRelativePath,
            ]);
        }

        $returnUrl = $this->resolveDocuSignReturnUrl(
            $docuSignServicio,
            (int) $contract->id,
            (int) $reservation->id,
            $data
        );

        try {
            $creation = DB::transaction(function () use ($reservation, $contract, $shouldRegenerate, $pdfRelativePath) {
                Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                $lockedContract = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
                $status = strtolower(trim((string) $lockedContract->docusign_status));
                $envelopeId = trim((string) $lockedContract->docusign_envelope_id);
                if ($status === 'completed' || $lockedContract->completed_at) {
                    throw new RuntimeException('El contrato ya fue completado y no puede generar otro envelope.');
                }
                if ($envelopeId !== '' && in_array($status, ['created', 'sent', 'delivered', 'signing'], true)) {
                    return ['reuse' => true, 'contract' => $lockedContract, 'envelope_id' => $envelopeId];
                }
                if ($envelopeId !== '' && in_array($status, ['voided', 'expired', 'error', 'declined'], true) && ! $shouldRegenerate) {
                    throw new RuntimeException('El envelope anterior ya no es vigente; solicita una regeneración explícita.');
                }

                $terms = is_array($lockedContract->terms_snapshot) ? $lockedContract->terms_snapshot : [];
                $docusign = (array) ($terms['docusign'] ?? []);
                $startedAt = ! empty($docusign['envelope_creation_started_at'])
                    ? \Illuminate\Support\Carbon::parse($docusign['envelope_creation_started_at']) : null;
                $existingTransactionId = trim((string) ($docusign['envelope_transaction_id'] ?? ''));
                if ($status === 'creating' && $startedAt?->gt(now()->subSeconds(45))) {
                    return ['in_progress' => true, 'contract' => $lockedContract];
                }

                $generation = max(1, (int) ($docusign['envelope_generation'] ?? 0));
                if ($status !== 'creating') {
                    $generation = max($generation, count((array) ($terms['contract_history'] ?? [])) + 1);
                    $existingTransactionId = hash('sha256', 'charter-contract:'.$lockedContract->id.':'.$generation);
                } elseif ($existingTransactionId === '') {
                    $existingTransactionId = hash('sha256', 'charter-contract:'.$lockedContract->id.':'.$generation);
                }
                $terms['docusign'] = [
                    ...$docusign,
                    'envelope_generation' => $generation,
                    'envelope_transaction_id' => $existingTransactionId,
                    'envelope_creation_started_at' => now()->toIso8601String(),
                    'pdf_path_for_envelope' => $pdfRelativePath,
                    'template_version' => data_get($terms, 'contract_document.template_version'),
                    'document_version' => data_get($terms, 'contract_document.document_version'),
                    'pdf_sha256_for_envelope' => data_get($terms, 'contract_document.pdf_sha256'),
                ];
                $lockedContract->forceFill([
                    'status' => 'generated',
                    'docusign_status' => 'creating',
                    'docusign_envelope_id' => null,
                    'terms_snapshot' => $terms,
                ])->save();

                return ['reuse' => false, 'contract' => $lockedContract->fresh(),
                    'transaction_id' => $existingTransactionId, 'pdf_path' => $pdfRelativePath];
            }, 3);

            if (! empty($creation['in_progress'])) {
                return response()->json(['success' => false, 'code' => 'DOCUSIGN_ENVELOPE_CREATION_IN_PROGRESS'], 409);
            }

            if (! empty($creation['reuse'])) {
                if (! $this->contractEnvelopeDocumentIsCurrent($creation['contract'], $contratoPdfServicio)) {
                    return response()->json([
                        'success' => false,
                        'code' => 'CONTRACT_ENVELOPE_DOCUMENT_REVIEW_REQUIRED',
                        'message' => 'El envelope activo no tiene una versión documental verificable. Se conservó sin cambios y requiere revisión antes de continuar la firma.',
                        'contract_id' => (int) $creation['contract']->id,
                        'reservation_id' => (int) $reservation->id,
                        'envelope_id' => (string) $creation['envelope_id'],
                    ], 409);
                }
                $signing = [
                    'contract' => $creation['contract'],
                    'envelope_id' => $creation['envelope_id'],
                    'signing_url' => $docuSignServicio->crearRecipientView(
                        (string) $creation['envelope_id'], (string) $creation['contract']->signer_name,
                        (string) $creation['contract']->signer_email, (string) $creation['contract']->client_user_id, $returnUrl,
                    ),
                ];
            } else {
                // This network request runs after the SQL transaction has committed.
                $pdfForEnvelope = $contratoPdfServicio->rutaAbsolutaContratoReserva((string) $creation['pdf_path']);
                try {
                    $envelopeId = $docuSignServicio->crearEnvelopeParaFirmaEmbebida(
                        $pdfForEnvelope,
                        (string) $creation['contract']->signer_name,
                        (string) $creation['contract']->signer_email,
                        (string) $creation['contract']->client_user_id,
                        (string) $creation['transaction_id'],
                    );
                } finally {
                    $contratoPdfServicio->limpiarRutaAbsoluta($pdfForEnvelope);
                }
                $storedContract = DB::transaction(function () use ($reservation, $creation, $envelopeId) {
                    Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                    $lockedContract = ContratoReserva::query()->whereKey($creation['contract']->id)->lockForUpdate()->firstOrFail();
                    $terms = is_array($lockedContract->terms_snapshot) ? $lockedContract->terms_snapshot : [];
                    if (! hash_equals((string) data_get($terms, 'docusign.envelope_transaction_id'), (string) $creation['transaction_id'])) {
                        throw new RuntimeException('La identidad de la solicitud de envelope cambió antes de persistir la respuesta.');
                    }
                    $replacementOperation = (array) data_get($terms, 'docusign.replacement_operation', []);
                    if (($replacementOperation['stage'] ?? null) === 'auto_cancelled_pending_new_envelope') {
                        $terms['docusign']['replacement_operation'] = [...$replacementOperation,
                            'stage' => 'auto_completed', 'new_envelope_id' => $envelopeId,
                            'completed_at' => now()->toIso8601String()];
                    }
                    $lockedContract->forceFill([
                        'status' => 'sent', 'docusign_status' => 'sent',
                        'docusign_envelope_id' => $envelopeId,
                        'terms_snapshot' => $terms,
                        'contract_pdf_path' => $creation['pdf_path'],
                        'document_url' => $creation['pdf_path'],
                        'generated_at' => $lockedContract->generated_at ?: now(),
                        'sent_at' => now(),
                    ])->save();
                    return $lockedContract->fresh();
                }, 3);
                // Recipient view is also an external call and is deliberately outside locks.
                $signing = [
                    'contract' => $storedContract,
                    'envelope_id' => $envelopeId,
                    'signing_url' => $docuSignServicio->crearRecipientView(
                        $envelopeId, (string) $storedContract->signer_name,
                        (string) $storedContract->signer_email, (string) $storedContract->client_user_id, $returnUrl,
                    ),
                ];
            }
        } catch (Throwable $exception) {
            $correlationId = (string) Str::uuid();
            Log::error('Fallo el flujo de firma del contrato Charter.', [
                'correlation_id' => $correlationId,
                'reservation_id' => $reservation->id,
                'contract_id' => $contract->id,
                'operation' => 'charter_docusign_signing',
                'exception' => get_class($exception),
            ]);
            try {
                DB::transaction(function () use ($reservation, $contract, $exception): void {
                    Reserva::query()->whereKey($reservation->id)->lockForUpdate()->first();
                    $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->first();
                    if (! $locked || strtolower((string) $locked->docusign_status) !== 'creating') return;
                    $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
                    $terms['docusign']['envelope_creation_error'] = get_class($exception);
                    $locked->forceFill(['terms_snapshot' => $terms])->save();
                }, 3);
            } catch (Throwable $auditException) {
                Log::warning('No fue posible guardar el resultado del intento DocuSign.', [
                    'contract_id' => $contract->id, 'message' => $auditException->getMessage(),
                ]);
            }
            return response()->json([
                'success' => false,
                'code' => 'CHARTER_DOCUSIGN_SIGNING_FAILED',
                'message' => 'No fue posible preparar la firma del contrato. Intenta nuevamente o contacta a soporte.',
                'correlation_id' => $correlationId,
            ], 422);
        }
        $contract = $signing['contract'];
        $envelopeId = $signing['envelope_id'];
        $signingUrl = $signing['signing_url'];

        $this->writeAudit($request, 'send', 'reservation_contracts', 'Contrato enviado a DocuSign para firma embebida.');

        return $this->ok([
            'contract' => $contract->fresh(),
            'reservation' => $reservation->fresh(['contract']),
            'signing_url' => $signingUrl,
            'recipient_view_url' => $signingUrl,
            'embedded_signing_url' => $signingUrl,
            'envelope_id' => $envelopeId,
            'docusign_debug' => $docusignDebug,
        ]);
    }

    private function resolveDocuSignReturnUrl(
        DocuSignServicio $docuSignServicio,
        int $contractId,
        int $reservationId,
        array $data = []
    ): string {
        foreach (['return_url', 'callback_url'] as $key) {
            $candidate = trim((string) ($data[$key] ?? ''));
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return $docuSignServicio->construirReturnUrl(
            $contractId,
            $data['return_path'] ?? null,
            [
                'reservation_id' => $reservationId,
                'refresh' => 'contract_status',
            ],
        );
    }

    /** Replace an unsigned stale Charter envelope only after live DocuSign verification. */
    private function replaceUnsignedLegacyCharterEnvelope(
        Request $request,
        Reserva $reservation,
        ContratoReserva $contract,
        string $envelopeId,
        DocuSignServicio $docuSign,
        ContratoPdfServicio $pdf,
    ): ?\Illuminate\Http\JsonResponse {
        if ($contract->completed_at || filled($contract->signed_pdf_path)) {
            return response()->json(['success' => false, 'code' => 'COMPLETED_CONTRACT_IMMUTABLE'], 409);
        }
        $keyHash = hash('sha256', 'charter-auto-v2:'.$contract->id.':'.$envelopeId);
        $claim = DB::transaction(function () use ($reservation, $contract, $envelopeId, $keyHash) {
            Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
            $docusign = (array) ($terms['docusign'] ?? []);
            $operation = (array) ($docusign['replacement_operation'] ?? []);
            if (($operation['stage'] ?? null) === 'auto_cancelled_pending_new_envelope'
                && blank($locked->docusign_envelope_id)) return ['resume' => true];
            $operationStage = (string) ($operation['stage'] ?? '');
            $operationUpdatedAt = $operation['updated_at'] ?? $operation['requested_at'] ?? null;
            $operationIsRecent = false;
            if (in_array($operationStage, ['auto_inspecting', 'auto_voiding'], true) && $operationUpdatedAt) {
                try {
                    $operationIsRecent = \Illuminate\Support\Carbon::parse($operationUpdatedAt)->gt(now()->subSeconds(60));
                } catch (Throwable) {
                    $operationIsRecent = true;
                }
            }
            if ($operationIsRecent) return ['busy' => true];
            if ($operationStage === 'auto_voiding') return ['recover' => $operation];
            if ((string) $locked->docusign_envelope_id !== $envelopeId
                || ! in_array(strtolower((string) $locked->docusign_status), ['created', 'sent', 'delivered', 'signing'], true)
                || $locked->completed_at || filled($locked->signed_pdf_path)) return ['changed' => true];
            $docusign['replacement_operation'] = ['automatic' => true, 'key_hash' => $keyHash,
                'stage' => 'auto_inspecting', 'envelope_id' => $envelopeId,
                'reason' => 'Automatic upgrade to '.ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
                'requested_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String()];
            $terms['docusign'] = $docusign;
            $locked->forceFill(['terms_snapshot' => $terms])->save();
            return ['claimed' => true];
        }, 3);
        if (! empty($claim['resume'])) {
            $request->attributes->set('charter_envelope_replacement_resume', true);
            return null;
        }
        $recoveryOperation = (array) ($claim['recover'] ?? []);
        if (! empty($claim['busy'])) return response()->json(['success' => false,
            'code' => 'CONTRACT_ENVELOPE_REPLACEMENT_IN_PROGRESS',
            'message' => 'Estamos verificando el contrato anterior antes de abrir la versión vigente. Intenta nuevamente en unos segundos.'], 409);
        if (! empty($claim['changed'])) return response()->json(['success' => false, 'code' => 'CONTRACT_ENVELOPE_CHANGED'], 409);

        try {
            $remote = $docuSign->inspeccionarEnvelopeCharter(
                $envelopeId,
                blank($recoveryOperation['staged_pdf_path'] ?? null),
            );
        } catch (Throwable $exception) {
            $this->recordAutomaticReplacementStage($contract, $keyHash, 'auto_review_required', ['exception' => get_class($exception)]);
            return response()->json(['success' => false, 'code' => 'CHARTER_ENVELOPE_INSPECTION_FAILED',
                'message' => 'No se pudo confirmar el estado del contrato en DocuSign. No se realizó ningún cambio; vuelve a intentarlo.'], 503);
        }

        $remoteStatus = strtolower((string) ($remote['status'] ?? 'unknown'));
        $recipientStates = (array) ($remote['recipients'] ?? []);
        $pending = ['created', 'sent', 'delivered'];
        $alreadyVoidedDuringRecovery = $recoveryOperation !== [] && $remoteStatus === 'voided';
        $recipientsUntouched = $recipientStates !== [] && collect($recipientStates)->every(
            fn ($r) => in_array(strtolower((string) ($r['status'] ?? 'unknown')), $pending, true));
        if ((! in_array($remoteStatus, $pending, true) && ! $alreadyVoidedDuringRecovery)
            || (! $alreadyVoidedDuringRecovery && ! $recipientsUntouched)) {
            $stage = $remoteStatus === 'completed' || collect($recipientStates)->contains(
                fn ($r) => strtolower((string) ($r['status'] ?? '')) === 'completed')
                ? 'partial_review_required' : 'auto_review_required';
            $this->recordAutomaticReplacementStage($contract, $keyHash, $stage,
                ['remote_status' => $remoteStatus, 'recipient_states' => $recipientStates]);
            return response()->json(['success' => false, 'code' => 'CONTRACT_ENVELOPE_DOCUMENT_REVIEW_REQUIRED',
                'message' => 'DocuSign indica actividad o un estado que requiere revisión. El contrato anterior se conservó sin cambios.',
                'contract_id' => (int) $contract->id, 'reservation_id' => (int) $reservation->id, 'envelope_id' => $envelopeId], 409);
        }
        $remoteHash = strtolower(trim((string) data_get($remote, 'document.sha256', '')));
        if (! preg_match('/^[a-f0-9]{64}$/', $remoteHash)) {
            $this->recordAutomaticReplacementStage($contract, $keyHash, 'auto_review_required', ['remote_status' => $remoteStatus]);
            return response()->json(['success' => false, 'code' => 'CONTRACT_ENVELOPE_DOCUMENT_REVIEW_REQUIRED',
                'message' => 'No se pudo verificar la versión del PDF en DocuSign. El contrato anterior se conservó sin cambios.'], 409);
        }
        $termsBeforeReplacement = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
        $documentBeforeReplacement = (array) ($termsBeforeReplacement['contract_document'] ?? []);
        try {
            $localCurrentHash = filled($contract->contract_pdf_path)
                ? strtolower((string) $pdf->sha256((string) $contract->contract_pdf_path)) : '';
        } catch (Throwable) {
            $localCurrentHash = '';
        }
        if ($this->contractPdfIsCurrent($contract, $pdf)
            && preg_match('/^[a-f0-9]{64}$/', $localCurrentHash)
            && hash_equals($localCurrentHash, $remoteHash)) {
            DB::transaction(function () use ($reservation, $contract, $envelopeId, $keyHash, $termsBeforeReplacement, $documentBeforeReplacement): void {
                Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
                $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
                $docusign = (array) ($terms['docusign'] ?? []);
                $operation = (array) ($docusign['replacement_operation'] ?? []);
                if ((string) $locked->docusign_envelope_id !== $envelopeId || ($operation['key_hash'] ?? null) !== $keyHash) {
                    throw new RuntimeException('Contract changed during remote PDF verification.');
                }
                $document = (array) ($terms['contract_document'] ?? $documentBeforeReplacement);
                $docusign['template_version'] = $document['template_version'] ?? ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION;
                $docusign['document_version'] = (int) ($document['document_version'] ?? 1);
                $docusign['pdf_path_for_envelope'] = $locked->contract_pdf_path;
                $docusign['pdf_sha256_for_envelope'] = $document['pdf_sha256'] ?? null;
                $docusign['replacement_operation'] = [...$operation, 'stage' => 'auto_verified_current',
                    'verified_remote_document_sha256' => $document['pdf_sha256'] ?? null,
                    'verified_at' => now()->toIso8601String()];
                $terms['docusign'] = $docusign;
                $locked->forceFill(['terms_snapshot' => $terms])->save();
            }, 3);
            return null;
        }
        $archivingPhase = 'read_document_bytes_from_inspection';
        $historicalBytes = data_get($remote, 'document.content');
        try {
            $documentId = trim((string) data_get($remote, 'document.document_id', '1')) ?: '1';
            $stagedPath = trim((string) ($recoveryOperation['staged_pdf_path'] ?? ''));
            $stagedHash = strtolower((string) ($recoveryOperation['staged_pdf_sha256'] ?? ''));
            if ($stagedPath !== '' && $stagedHash !== '' && hash_equals($remoteHash, $stagedHash)
                && hash_equals($remoteHash, strtolower($pdf->sha256($stagedPath)))) {
                $archive = ['path' => $stagedPath, 'sha256' => $stagedHash];
            } else {
                if (! is_string($historicalBytes) || $historicalBytes === '') {
                    $archivingPhase = 'download_document_from_docusign';
                    $historicalBytes = $docuSign->descargarDocumentoEnvelopeCharter($envelopeId, $documentId);
                }
                $archivingPhase = 'validate_downloaded_document';
                $bytes = $historicalBytes;
                if (! hash_equals($remoteHash, hash('sha256', $bytes))) throw new RuntimeException('Remote PDF hash mismatch.');
                $archivingPhase = 'write_and_readback_document';
                $archive = $pdf->archivarDocumentoEnvelope(
                    (int) $reservation->id,
                    $envelopeId,
                    $bytes,
                    (string) $request->header('X-Correlation-ID', ''),
                    (int) $reservation->flight_request_id,
                );
            }
            $archivingPhase = 'verify_archive_hash';
            if (! hash_equals($remoteHash, strtolower((string) ($archive['sha256'] ?? '')))) throw new RuntimeException('Archived PDF hash mismatch.');
        } catch (Throwable $exception) {
            $exceptionCode = (int) $exception->getCode();
            $this->recordAutomaticReplacementStage($contract, $keyHash, 'auto_review_required',
                ['exception' => get_class($exception), 'remote_document_sha256' => $remoteHash,
                    'archive_failure_phase' => $archivingPhase]);
            Log::error('Automatic Charter envelope archive failed before the old envelope was cancelled.', [
                'correlation_id' => (string) $request->header('X-Correlation-ID', ''),
                'flight_request_id' => $reservation->flight_request_id,
                'reservation_id' => $reservation->id,
                'envelope_id' => $envelopeId,
                'operation' => 'archive_legacy_envelope_document',
                'phase' => $archivingPhase,
                'docusign_http_status' => $exceptionCode >= 100 && $exceptionCode <= 599 ? $exceptionCode : null,
                'storage_disk' => 'charter_private',
                'write_result' => str_contains($archivingPhase, 'write') ? 'failed_or_unverified' : 'not_started',
                'pdf_size_bytes' => is_string($historicalBytes) ? strlen($historicalBytes) : null,
                'pdf_sha256' => $remoteHash,
                'exception_type' => get_class($exception),
            ]);
            return response()->json(['success' => false, 'code' => 'ENVELOPE_DOCUMENT_ARCHIVE_FAILED',
                'message' => 'No se pudo preservar y verificar el PDF anterior. El envelope sigue vigente y no se creó otro.'], 503);
        }
        $this->recordAutomaticReplacementStage($contract, $keyHash, 'auto_voiding', [
            'staged_pdf_path' => $archive['path'], 'staged_pdf_sha256' => $remoteHash,
            'remote_status' => $remoteStatus, 'recipient_states' => $recipientStates]);
        try {
            if ($remoteStatus !== 'voided') {
                $docuSign->cancelarEnvelopeCharter($envelopeId,
                    'Actualización automática al contrato Charter '.ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION);
            }
            $afterCancel = $remoteStatus === 'voided' ? $remote : $docuSign->inspeccionarEnvelopeCharter($envelopeId, false, false);
            if (strtolower((string) ($afterCancel['status'] ?? 'unknown')) !== 'voided') {
                throw new RuntimeException('DocuSign did not confirm voided status.');
            }
        } catch (Throwable $exception) {
            $this->recordAutomaticReplacementStage($contract, $keyHash, 'auto_voiding', [
                'exception' => get_class($exception), 'staged_pdf_path' => $archive['path'], 'staged_pdf_sha256' => $remoteHash]);
            return response()->json(['success' => false, 'code' => 'DOCUSIGN_ENVELOPE_CANCELLATION_UNCONFIRMED',
                'message' => 'DocuSign no confirmó la cancelación del contrato anterior. Se conservó su historial y no se creó otro envelope.'], 503);
        }

        DB::transaction(function () use ($reservation, $contract, $envelopeId, $remote, $remoteHash, $archive, $keyHash, $afterCancel) {
            Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
            $docusign = (array) ($terms['docusign'] ?? []);
            $operation = (array) ($docusign['replacement_operation'] ?? []);
            if (($operation['key_hash'] ?? null) !== $keyHash || (string) $locked->docusign_envelope_id !== $envelopeId
                || $locked->completed_at || filled($locked->signed_pdf_path)) throw new RuntimeException('Contract changed during replacement.');
            $history = array_values((array) ($terms['envelope_history'] ?? []));
            if (! collect($history)->contains(fn ($item) => (string) ($item['envelope_id'] ?? '') === $envelopeId)) {
                $document = (array) ($terms['contract_document'] ?? []);
                $history[] = ['envelope_id' => $envelopeId, 'remote_status_before_replacement' => $remote['status'] ?? 'unknown',
                    'remote_document_sha256' => $remoteHash, 'remote_document_id' => data_get($remote, 'document.document_id'),
                    'archived_remote_pdf_path' => $archive['path'], 'local_pdf_path' => $locked->contract_pdf_path,
                    'local_pdf_sha256' => $document['pdf_sha256'] ?? null, 'template_version' => $document['template_version'] ?? null,
                    'document_version' => $document['document_version'] ?? null, 'envelope_created_at' => $remote['created_at'] ?? null,
                    'envelope_status_changed_at' => data_get($afterCancel, 'status_changed_at') ?? ($remote['status_changed_at'] ?? null),
                    'recipient_states' => $remote['recipients'] ?? [],
                    'replacement_reason' => 'Automatic upgrade to '.ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
                    'replaced_automatically' => true, 'voided_at' => now()->toIso8601String()];
            }
            $terms['envelope_history'] = $history;
            $docusign['previous_envelope_ids'] = array_values(array_unique([...((array) ($docusign['previous_envelope_ids'] ?? [])), $envelopeId]));
            $docusign['replacement_operation'] = [...$operation, 'stage' => 'auto_cancelled_pending_new_envelope',
                'cancelled_at' => now()->toIso8601String()];
            $terms['docusign'] = $docusign;
            $locked->forceFill(['status' => 'generated', 'docusign_status' => 'voided', 'docusign_envelope_id' => null,
                'terms_snapshot' => $terms])->save();
        }, 3);
        $request->attributes->set('charter_envelope_replacement_resume', true);
        return null;
    }

    private function recordAutomaticReplacementStage(ContratoReserva $contract, string $keyHash, string $stage, array $metadata = []): void
    {
        DB::transaction(function () use ($contract, $keyHash, $stage, $metadata): void {
            $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->first();
            if (! $locked) return;
            $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
            $docusign = (array) ($terms['docusign'] ?? []);
            $operation = (array) ($docusign['replacement_operation'] ?? []);
            if (($operation['key_hash'] ?? null) !== $keyHash) return;
            $docusign['replacement_operation'] = [...$operation, ...$metadata, 'stage' => $stage,
                'updated_at' => now()->toIso8601String()];
            $terms['docusign'] = $docusign;
            $locked->forceFill(['terms_snapshot' => $terms])->save();
        }, 3);
    }

    public function signContract(
        Request $request,
        mixed $reservation,
        ContratoReservaServicio $contratoReservaServicio,
        ContratoPdfServicio $contratoPdfServicio,
    ) {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);

        return response()->json([
            'success' => false,
            'code' => 'CLIENT_CONTRACT_CONFIRMATION_FORBIDDEN',
            'message' => 'El estado firmado solo puede confirmarse con un envelope completed de DocuSign.',
        ], 422);
    }

    public function cancel(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);

        $reservation->loadMissing(['flightRequest', 'latestPayment', 'contract', 'aircraft', 'provider']);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if (in_array(strtolower(trim((string) ($reservation->status ?? ''))), ['cancelled', 'canceled'], true)) {
            return $this->ok([
                'reservation' => $this->appendReservationStripeState($reservation->fresh(['flightRequest', 'payments', 'contract'])),
                'flight_request' => $reservation->flightRequest
                    ? $reservation->flightRequest->fresh(['reservation'])
                    : null,
            ]);
        }

        $flightRequest = $reservation->flightRequest;
        abort_if(! $flightRequest, 409, 'La reserva no tiene una solicitud asociada para cancelarse.');

        $effectiveDeparture = $flightRequest->departure_datetime
            ?? $flightRequest->legs()->orderBy('departure_datetime')->value('departure_datetime');
        $currentWorkflowStatus = strtolower(trim((string) ($flightRequest->workflow_status ?? '')));
        $currentRequestStatus = strtolower(trim((string) ($flightRequest->status ?? '')));
        $hasStarted = filled($effectiveDeparture) && now()->greaterThanOrEqualTo($effectiveDeparture);

        abort_if(
            $hasStarted
                || in_array($currentWorkflowStatus, ['tracking_live', 'en curso', 'vuelo en curso'], true)
                || in_array($currentRequestStatus, ['tracking_live', 'completed', 'finalizada'], true),
            409,
            'No puedes cancelar una reserva una vez iniciado el vuelo.'
        );

        $cancellationReason = trim((string) ($data['reason'] ?? '')) !== ''
            ? trim((string) $data['reason'])
            : 'Cancelada por el cliente desde el portal.';

        $reservation = $this->reservationLifecycleService->cancelReservation($reservation, $cancellationReason, $request->user());

        return $this->ok([
            'reservation' => $this->appendReservationStripeState($reservation),
            'flight_request' => $reservation->flightRequest
                ? $reservation->flightRequest->fresh(['reservation'])
                : null,
        ]);
    }

    public function rateService(Request $request, mixed $reservation)
    {
        $reservation = $this->resolveReservation($reservation);
        $this->authorizeReservationClient($request, $reservation);
        abort_if($reservation->status !== 'completed', 409, 'Solo puedes calificar servicios finalizados.');

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string'],
        ]);

        $review = CalificacionServicio::updateOrCreate(
            [
                'reservation_id' => $reservation->id,
                'user_id' => $request->user()->id,
            ],
            [
                'rating' => $data['rating'],
                'comment' => $data['comment'] ?? null,
                'submitted_at' => now(),
            ]
        );

        $this->writeAudit($request, 'create', 'service_reviews', 'Cliente califico el servicio.');

        return $this->ok([
            'review' => $review,
            'reservation' => $reservation->fresh(['review']),
        ]);
    }

    private function authorizeReservationClient(Request $request, Reserva $reservation): void
    {
        abort_if($reservation->client_id !== $request->user()->id && ! $request->user()->hasRole('admin'), 403);
    }

    private function resolveReservation(mixed $identifier): Reserva
    {
        if ($identifier instanceof Reserva) {
            return $identifier->load(['quote', 'aircraft', 'provider', 'legs', 'contract', 'review', 'payments']);
        }

        $normalizedIdentifier = $this->normalizeReservationIdentifier($identifier);

        return Reserva::with(['quote', 'aircraft', 'provider', 'legs', 'contract', 'review', 'payments'])
            ->where('id', $normalizedIdentifier)
            ->firstOrFail();
    }

    private function normalizeReservationIdentifier(mixed $value): string
    {
        if ($value instanceof Reserva) {
            return (string) $value->getKey();
        }

        if (is_array($value)) {
            return $this->normalizeReservationIdentifier(
                $value['reservation_id'] ?? $value['id'] ?? ''
            );
        }

        if (is_object($value)) {
            return $this->normalizeReservationIdentifier(
                $value->reservation_id ?? $value->id ?? ''
            );
        }

        $normalizedValue = trim((string) $value);

        if ($normalizedValue === '') {
            return '';
        }

        if (str_starts_with($normalizedValue, '{') || str_starts_with($normalizedValue, '[')) {
            try {
                $decoded = json_decode($normalizedValue, true, 512, JSON_THROW_ON_ERROR);

                return $this->normalizeReservationIdentifier($decoded);
            } catch (JsonException) {
                return $normalizedValue;
            }
        }

        return $normalizedValue;
    }

    private function buildReservationContract(Reserva $reservation, bool $regenerate = false): ContratoReserva
    {
        return DB::transaction(function () use ($reservation, $regenerate) {
            $locked = Reserva::query()->lockForUpdate()->findOrFail($reservation->id);
            $locked->setRelation('contract', $locked->contract()->lockForUpdate()->first());

            if ($locked->is_test
                && app(\App\Servicios\Pagos\CharterTestOperationScopeService::class)->mode() === 'test') {
                app(\App\Servicios\Pagos\CharterTestOperationScopeService::class)->assertAuthorized(
                    $locked->client()->firstOrFail(),
                );

                return $this->buildSyntheticCharterTestContract($locked);
            }

            return $this->performBuildReservationContract($locked, $regenerate);
        });
    }

    private function buildSyntheticCharterTestContract(Reserva $reservation): ContratoReserva
    {
        $existing = $reservation->contract;
        if ($existing && $existing->is_test && $existing->completed_at
            && data_get($existing->terms_snapshot, 'charter_test_contract.synthetic') === true) {
            return $existing;
        }
        abort_if($existing && filled($existing->docusign_envelope_id), 409, 'CHARTER_TEST_REAL_ENVELOPE_FORBIDDEN');

        $reservation = $this->commercialSnapshotService->persistIfMissing($reservation);
        $snapshot = [
            ...(array) $reservation->commercial_snapshot,
            'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash,
            'reservation_code' => $reservation->reservation_code,
            'itinerary_segments' => $this->contractItinerarySegments($reservation),
            'charter_test_contract' => [
                'synthetic' => true,
                'commercially_valid' => false,
                'signature_simulated' => true,
                'environment' => 'test',
            ],
        ];
        $attributes = [
            'contract_code' => $existing?->contract_code ?: 'TST-CTR-'.$reservation->id,
            'status' => 'completed',
            'terms_snapshot' => $snapshot,
            'docusign_envelope_id' => null,
            'docusign_status' => 'completed',
            'signed_by_user_id' => null,
            'client_user_id' => $reservation->client_id,
            'signer_name' => 'Synthetic Charter TEST record',
            'signer_email' => null,
            'generated_at' => now(),
            'signed_at' => null,
            'completed_at' => now(),
        ];
        if ($existing) {
            abort_if($existing->completed_at || strtolower((string) $existing->docusign_status) === 'completed',
                409, 'CHARTER_TEST_COMPLETED_CONTRACT_IMMUTABLE');
            $existing->forceFill($attributes)->save();
            $contract = $existing->fresh();
        } else {
            $contract = $reservation->contract()->create($attributes);
            $contract->forceFill(['is_test' => true])->save();
        }

        return $contract;
    }

    /** @return array{path?: string, error?: string, message?: string} */
    private function ensureCurrentCharterPdf(Reserva $reservation, ContratoReserva $contract, ContratoPdfServicio $pdf): array
    {
        return DB::transaction(function () use ($reservation, $contract, $pdf): array {
            $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->completed_at || strtolower((string) $locked->docusign_status) === 'completed' || filled($locked->signed_pdf_path)) {
                return [
                    'error' => 'CONTRACT_ALREADY_COMPLETED',
                    'message' => 'El contrato firmado se conserva y no puede regenerarse.',
                ];
            }

            $status = strtolower(trim((string) $locked->docusign_status));
            $envelopeId = trim((string) $locked->docusign_envelope_id);
            if ($envelopeId !== '' && in_array($status, ['created', 'sent', 'delivered', 'signing'], true)) {
                if (! $this->contractEnvelopeDocumentIsCurrent($locked, $pdf)) {
                    return [
                        'error' => 'CONTRACT_ENVELOPE_DOCUMENT_REVIEW_REQUIRED',
                        'message' => 'El envelope activo no tiene una versión documental verificable. Se conservó sin cambios y requiere revisión antes de continuar la firma.',
                    ];
                }

                return ['path' => (string) $locked->contract_pdf_path];
            }

            if ($this->contractPdfIsCurrent($locked, $pdf)) {
                return ['path' => (string) $locked->contract_pdf_path];
            }

            $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
            $previousDocument = is_array($terms['contract_document'] ?? null) ? $terms['contract_document'] : [];
            $oldPath = trim((string) $locked->contract_pdf_path);
            $oldHash = $oldPath !== '' ? $pdf->sha256($oldPath) : null;
            $history = array_values((array) ($terms['document_history'] ?? []));
            if ($oldPath !== '' || $previousDocument !== []) {
                $history[] = [
                    'path' => $oldPath !== '' ? $oldPath : null,
                    'template_version' => $previousDocument['template_version'] ?? null,
                    'document_version' => $previousDocument['document_version'] ?? null,
                    'pdf_sha256' => $previousDocument['pdf_sha256'] ?? $oldHash,
                    'generated_at' => $previousDocument['generated_at'] ?? $locked->generated_at?->toIso8601String(),
                    'archived_at' => now()->toIso8601String(),
                ];
            }

            $newPath = $pdf->guardarContratoReserva(
                (string) $locked->contract_code,
                (int) $reservation->id,
                $this->buildContractPdfPayload($reservation, $locked),
            );
            $sha256 = $pdf->sha256($newPath);
            if (! is_string($sha256) || ! preg_match('/^[a-f0-9]{64}$/', $sha256)) {
                throw new RuntimeException('El PDF Charter generado no pasó la validación SHA-256.');
            }

            $documentVersion = max(1, (int) ($previousDocument['document_version'] ?? 0) + 1);
            $terms['document_history'] = $history;
            $terms['contract_document'] = [
                'template_version' => ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
                'document_version' => $documentVersion,
                'pdf_sha256' => $sha256,
            'signature_anchor' => '/sig_cliente/',
                'pdf_path' => $newPath,
                'generated_at' => now()->toIso8601String(),
                'source_template' => 'resources/views/pdf/contract.blade.php',
            ];
            $locked->forceFill([
                'contract_pdf_path' => $newPath,
                'document_url' => null,
                'terms_snapshot' => $terms,
            ])->save();

            Log::info('Charter contract PDF versioned', [
                'reservation_id' => (int) $reservation->id,
                'contract_id' => (int) $locked->id,
                'document_version' => $documentVersion,
                'template_version' => ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
                'pdf_sha256' => $sha256,
                'archived_previous_pdf' => $oldPath !== '',
            ]);

            return ['path' => $newPath];
        }, 3);
    }

    private function contractPdfIsCurrent(ContratoReserva $contract, ContratoPdfServicio $pdf): bool
    {
        $terms = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
        $document = (array) ($terms['contract_document'] ?? []);
        $path = trim((string) $contract->contract_pdf_path);
        $expectedHash = strtolower(trim((string) ($document['pdf_sha256'] ?? '')));

        if ($path === ''
            || ($document['template_version'] ?? null) !== ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION
            || (int) ($document['document_version'] ?? 0) < 1
            || ($document['signature_anchor'] ?? null) !== '/sig_cliente/'
            || ($document['pdf_path'] ?? null) !== $path
            || ! preg_match('/^[a-f0-9]{64}$/', $expectedHash)) {
            return false;
        }

        $actualHash = $pdf->sha256($path);

        return is_string($actualHash) && hash_equals($expectedHash, strtolower($actualHash));
    }

    private function contractEnvelopeDocumentIsCurrent(ContratoReserva $contract, ContratoPdfServicio $pdf): bool
    {
        if (! $this->contractPdfIsCurrent($contract, $pdf)) {
            return false;
        }

        $terms = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
        $document = (array) ($terms['contract_document'] ?? []);
        $docusign = (array) ($terms['docusign'] ?? []);

        return ($docusign['template_version'] ?? null) === ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION
            && (int) ($docusign['document_version'] ?? 0) === (int) ($document['document_version'] ?? -1)
            && ($docusign['pdf_path_for_envelope'] ?? null) === ($contract->contract_pdf_path ?? null)
            && is_string($docusign['pdf_sha256_for_envelope'] ?? null)
            && hash_equals((string) $document['pdf_sha256'], (string) $docusign['pdf_sha256_for_envelope']);
    }

    private function performBuildReservationContract(Reserva $reservation, bool $regenerate): ContratoReserva
    {
        abort_if($reservation->is_test, 409, 'CHARTER_TEST_CONTRACT_GENERATION_NOT_IMPLEMENTED');
        $reservation = $this->commercialSnapshotService->persistIfMissing($reservation);
        $existing = $reservation->contract;

        if (
            $existing
            && (strtolower((string) $existing->docusign_status) === 'completed' || $existing->completed_at)
        ) {
            return $existing;
        }

        if ($existing && (! $regenerate || (filled($existing->docusign_envelope_id) && in_array(strtolower((string) $existing->docusign_status), ['created', 'sent', 'delivered', 'signing'], true)))) {
            if (blank($existing->docusign_envelope_id) && ! $existing->completed_at) {
                return $this->freezeMissingContractItinerary($reservation, $existing);
            }

            return $existing;
        }

        $existingTerms = is_array($existing?->terms_snapshot) ? $existing->terms_snapshot : [];
        $previousVersions = (array) ($existingTerms['contract_history'] ?? []);
        $previousEnvelopeIds = array_values(array_unique(array_filter([
            ...((array) data_get($existingTerms, 'docusign.previous_envelope_ids', [])),
            $existing?->docusign_envelope_id,
        ], fn ($id) => is_string($id) && trim($id) !== '')));
        if ($existing && $regenerate && filled($existing->docusign_envelope_id)) {
            $previousVersions[] = [
                'envelope_id' => (string) $existing->docusign_envelope_id,
                'docusign_status' => (string) $existing->docusign_status,
                'contract_pdf_path' => $existing->contract_pdf_path,
                'signed_pdf_path' => $existing->signed_pdf_path,
                'terms_snapshot' => $existingTerms,
                'generated_at' => $existing->generated_at?->toIso8601String(),
                'sent_at' => $existing->sent_at?->toIso8601String(),
                'archived_at' => now()->toIso8601String(),
            ];
        }

        $payload = [
            'contract_code' => $existing?->contract_code ?? 'CTR-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
            'status' => 'generated',
            'generated_at' => now(),
            'signed_by_user_id' => null,
            'signed_at' => null,
            'terms_snapshot' => [
                ...($reservation->commercial_snapshot ?? []),
                'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash,
                'reservation_code' => $reservation->reservation_code,
                'contract_history' => $previousVersions,
                'docusign' => ['previous_envelope_ids' => $previousEnvelopeIds],
                'itinerary_segments' => $this->contractItinerarySegments($reservation),
                'conditions' => [
                    'Pago requerido antes de confirmacion final.',
                    'Operacion sujeta a condiciones de seguridad y slot.',
                    'Cualquier cambio relevante queda registrado en historial operativo.',
                ],
            ],
        ];

        if ($existing && $regenerate) {
            $payload['contract_pdf_path'] = null;
            $payload['document_url'] = null;
            $payload['docusign_envelope_id'] = null;
            $payload['sent_at'] = null;
            $payload['signed_pdf_path'] = null;
        }

        if ($existing) {
            $existing->update($payload);

            return $existing;
        }

        return $reservation->contract()->create($payload);
    }

    private function buildContractPdfPayload(Reserva $reservation, ContratoReserva $contract): array
    {
        $snapshot = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
        $clientSnapshot = is_array($snapshot['client_contract_snapshot'] ?? null)
            ? $snapshot['client_contract_snapshot']
            : [];
        $conditions = array_values(array_filter(
            $snapshot['conditions'] ?? [],
            fn ($value) => is_string($value) && trim($value) !== ''
        ));
        $segments = $this->buildPdfItinerarySegments($reservation, $contract);
        $route = $this->buildPdfRouteLabel($segments);
        $currency = strtoupper((string) ($clientSnapshot['currency'] ?? $snapshot['currency'] ?? $reservation->currency ?? 'USD'));
        $finalPriceValue = $this->parsePdfMoney($clientSnapshot['final_price'] ?? $snapshot['amount'] ?? $reservation->total_amount);
        $depositValue = $this->parsePdfMoney($clientSnapshot['deposit_amount'] ?? null);
        if ($depositValue <= 0 && $finalPriceValue > 0) {
            $depositValue = $finalPriceValue * 0.5;
        }

        $pricingRows = [
            ['label' => 'Costo total del servicio', 'amount' => $finalPriceValue],
        ];

        return [
            'contract' => $contract,
            'reservation' => $reservation->loadMissing(['client', 'provider', 'aircraft', 'legs', 'flightRequest']),
            'snapshot' => $snapshot,
            'clientSnapshot' => $clientSnapshot,
            'conditions' => $conditions,
            'segments' => $segments,
            'route' => $route,
            'currency' => $currency,
            'departureDate' => $segments[0]['departure_label'] ?? 'Pendiente',
            'aircraft' => $clientSnapshot['aircraft'] ?? optional($reservation->aircraft)->model ?? 'Por definir',
            'aircraftCategory' => $clientSnapshot['aircraft_category'] ?? optional($reservation->aircraft)->category ?? 'Por definir',
            'passengers' => $clientSnapshot['passengers'] ?? ($reservation->flightRequest?->passengers ? $reservation->flightRequest->passengers.' pasajeros' : 'Por definir'),
            'customerName' => $clientSnapshot['customer_name'] ?? optional($reservation->client)->name ?? 'Cliente',
            'customerRepresentative' => $clientSnapshot['customer_representative'] ?? optional($reservation->client)->name ?? 'Cliente',
            'customerAddress' => $clientSnapshot['customer_address'] ?? 'Domicilio por confirmar',
            'serviceTier' => $clientSnapshot['service_tier'] ?? 'Servicio ejecutivo privado',
            'operator' => $clientSnapshot['operator'] ?? optional($reservation->provider)->commercial_name ?? optional($reservation->provider)->company_name ?? 'Operador por confirmar',
            'contractDate' => $clientSnapshot['contract_date'] ?? optional($contract->signed_at ?: $contract->generated_at)->format('d/m/Y') ?? now()->format('d/m/Y'),
            'finalPrice' => $this->formatPdfMoney($finalPriceValue, $currency),
            'depositText' => $depositValue > 0 ? $this->formatPdfMoney($depositValue, $currency).' (50% del costo total)' : 'Depósito por definir',
            'balanceText' => $this->formatPdfMoney(max($finalPriceValue - $depositValue, 0), $currency),
            'pricingRows' => $pricingRows,
            'logoPath' => public_path('logo.png'),
            'providerSignaturePath' => public_path('AUTOGRAFO/AUTOGRAFO JEFE.png'),
            'clientSignatureDataUrl' => data_get($snapshot, 'client_signature.data_url', ''),
            'bankAccounts' => [
                [
                    'bank' => 'BANBAJÍO',
                    'account' => '046 76313 20201',
                    'clabe' => '0304 209000 4337 2636',
                    'beneficiary' => 'TRANSPORTACIÓN EXITOSA BELLIKAI S.A. DE C.V.',
                    'rfc' => 'TEB231030NU9',
                ],
                [
                    'bank' => 'BANREGIO',
                    'account' => '247 96234 0011',
                    'clabe' => '05842 0000 150761410',
                    'beneficiary' => 'TRANSPORTACIÓN EXITOSA BELLIKAI S.A. DE C.V.',
                    'rfc' => 'TEB231030NU9',
                ],
                [
                    'bank' => 'BBVA',
                    'account' => '0122 912627',
                    'clabe' => '01243 800122 9126272',
                    'beneficiary' => 'TRANSPORTACIÓN EXITOSA BELLIKAI S.A. DE C.V.',
                    'rfc' => 'TEB231030NU9',
                ],
            ],
            'includesItems' => [
                'Aeronave y tripulación asignada para la ruta contratada.',
                'Coordinación operativa y seguimiento comercial de SKY Group / Red Aviation.',
                'Combustible y operación contemplados en la cotización validada.',
                'Uso de aeronave conforme al itinerario confirmado en este Anexo A.',
            ],
            'excludesItems' => [
                'Catering especial no contemplado expresamente.',
                'Transporte terrestre, hospedaje o concierge fuera del alcance contratado.',
                'Cambios de itinerario solicitados por el Cliente después de la firma.',
                'Tiempos de espera extraordinarios, permisos especiales o costos por reprogramación.',
            ],
        ];
    }

    private function resolvePreferredContractHtml(array $data, array $termsSnapshot): string
    {
        $candidates = [
            $data['full_contract_html'] ?? null,
            $data['document_html'] ?? null,
            $data['contract_html'] ?? null,
            $data['contract_markup'] ?? null,
            $termsSnapshot['full_contract_html'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $normalized = trim((string) ($candidate ?? ''));
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '';
    }

    private function resolvePreferredContractText(array $data, array $termsSnapshot): string
    {
        $candidates = [
            $data['full_contract_text'] ?? null,
            $data['contract_plain_text'] ?? null,
            $termsSnapshot['full_contract_text'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $normalized = trim((string) ($candidate ?? ''));
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '';
    }

    private function buildPdfItinerarySegments(Reserva $reservation, ContratoReserva $contract): array
    {
        $storedSegments = data_get($contract->terms_snapshot, 'itinerary_segments');
        if (is_array($storedSegments)) {
            return array_values(array_filter($storedSegments, 'is_array'));
        }

        return $this->contractItinerarySegments($reservation);
    }

    private function buildPdfRouteLabel(array $segments, string $fallback = ''): string
    {
        $path = [];
        foreach ($segments as $index => $segment) {
            $origin = trim((string) ($segment['origin'] ?? ''));
            $destination = trim((string) ($segment['destination'] ?? ''));
            if ($index === 0 && $origin !== '') {
                $path[] = $origin;
            }
            if ($destination !== '') {
                $path[] = $destination;
            }
        }

        if (count($path) >= 2) {
            return implode(' → ', $path);
        }

        return trim($fallback) !== '' ? $fallback : 'Ruta por confirmar';
    }

    /** Build the immutable passenger itinerary from persisted booking legs. */
    private function contractItinerarySegments(Reserva $reservation): array
    {
        $reservation->loadMissing([
            'legs.originAirport',
            'legs.destinationAirport',
            'flightRequest.legs.originAirport',
            'flightRequest.legs.destinationAirport',
        ]);
        $legs = $reservation->legs
            ->sortBy(fn ($leg) => [(int) $leg->leg_order, (int) $leg->id])
            ->values();
        if ($legs->isEmpty()) {
            $legs = $reservation->flightRequest?->legs
                ?->sortBy(fn ($leg) => [(int) $leg->leg_order, (int) $leg->id])
                ->values() ?? collect();
        }

        return $legs
            ->reject(fn ($leg) => $this->isOperationalRepositioningLeg($leg))
            ->values()
            ->map(function ($leg, int $index): array {
                $originAirport = $leg->originAirport;
                $destinationAirport = $leg->destinationAirport;
                $departure = $this->formatContractLegDateTime($leg->departure_datetime, $originAirport?->timezone);
                $arrival = $this->formatContractLegDateTime($leg->arrival_datetime, $destinationAirport?->timezone);

                return [
                    'order' => $index + 1,
                    'origin' => $this->contractAirportLabel((string) ($leg->origin ?? ''), $originAirport),
                    'destination' => $this->contractAirportLabel((string) ($leg->destination ?? ''), $destinationAirport),
                    'departure' => $departure['iso'] ?? '',
                    'departure_date' => $departure['date'] ?? '',
                    'departure_time' => $departure['time'] ?? '',
                    'departure_timezone' => $departure['timezone'] ?? '',
                    'departure_label' => $departure['label'] ?? '',
                    'arrival' => $arrival['iso'] ?? '',
                    'arrival_date' => $arrival['date'] ?? '',
                    'arrival_time' => $arrival['time'] ?? '',
                    'arrival_timezone' => $arrival['timezone'] ?? '',
                ];
            })
            ->all();
    }

    private function isOperationalRepositioningLeg(object $leg): bool
    {
        $type = strtolower(trim((string) ($leg->segment_type ?? $leg->flight_type ?? $leg->type ?? '')));
        $status = strtolower(trim((string) ($leg->status ?? '')));

        return (bool) ($leg->is_repositioning ?? false)
            || in_array($type, ['reposition', 'repositioning', 'positioning', 'empty_leg'], true)
            || in_array($status, ['reposition', 'repositioning', 'positioning', 'empty_leg'], true);
    }

    private function contractAirportLabel(string $storedCode, mixed $airport): string
    {
        $code = trim((string) ($airport?->icao ?: $airport?->iata ?: $storedCode));
        $city = trim((string) ($airport?->city ?? ''));

        return $city !== '' && $code !== '' && ! str_contains($code, $city)
            ? $code.' · '.$city
            : ($code !== '' ? $code : 'Aeropuerto por confirmar');
    }

    private function formatContractLegDateTime(mixed $value, ?string $timezone): array
    {
        if (! $value) {
            return [];
        }

        try {
            $dateTime = $value instanceof \DateTimeInterface
                ? \Illuminate\Support\Carbon::instance($value)
                : \Illuminate\Support\Carbon::parse((string) $value);
            $local = \Illuminate\Support\Carbon::createFromFormat(
                '!Y-m-d H:i:s',
                $dateTime->format('Y-m-d H:i:s'),
                $timezone ?: 'UTC',
            );
            if (! $local) {
                return [];
            }
        } catch (Throwable) {
            return [];
        }

        $timezoneLabel = $timezone ? $local->format('T') : '';

        return [
            'iso' => $local->toIso8601String(),
            'date' => $local->format('d/m/Y'),
            'time' => $local->format('H:i'),
            'timezone' => $timezoneLabel,
            'label' => trim($local->format('d/m/Y H:i').' '.$timezoneLabel),
        ];
    }

    private function freezeMissingContractItinerary(Reserva $reservation, ContratoReserva $contract): ContratoReserva
    {
        $terms = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
        if (is_array($terms['itinerary_segments'] ?? null)) {
            return $contract;
        }

        $terms['itinerary_segments'] = $this->contractItinerarySegments($reservation);
        $contract->forceFill([
            'terms_snapshot' => $terms,
        ])->save();

        return $contract->fresh();
    }

    private function parsePdfMoney(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        $normalized = preg_replace('/[^\d,.\-]/', '', trim((string) $value)) ?? '';
        if ($normalized === '') {
            return 0.0;
        }

        if (str_contains($normalized, ',') && str_contains($normalized, '.')) {
            $normalized = strrpos($normalized, ',') > strrpos($normalized, '.')
                ? str_replace('.', '', $normalized)
                : str_replace(',', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        } elseif (str_contains($normalized, ',') && ! str_contains($normalized, '.')) {
            $normalized = str_replace(',', '.', $normalized);
        }

        return is_numeric($normalized) ? (float) $normalized : 0.0;
    }

    private function formatPdfMoney(float $amount, string $currency = 'USD'): string
    {
        return '$'.number_format($amount, 2, '.', ',').' '.strtoupper($currency);
    }
}
