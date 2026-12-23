<?php

namespace App\Http\Controladores;

use App\Modelos\AccessPayment;
use App\Modelos\AircraftBillingPayment;
use App\Modelos\Notificacion;
use App\Modelos\Pago;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Suscripcion;
use App\Modelos\SuscripcionAeronave;
use App\Modelos\Usuario;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Billing\BillingConsistencyServicio;
use App\Servicios\Billing\FlightMembershipService;
use App\Servicios\Billing\ProviderAircraftSubscriptionService;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\Pagos\StripeWebhookSignatureVerifier;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use App\Servicios\RedAviation\ProviderFlightNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Stripe;
use Stripe\Subscription;
use RuntimeException;
use Throwable;

class StripeWebhookControlador extends ControladorBase
{
    private readonly AircraftAvailabilityService $aircraftAvailabilityService;

    private readonly FlightMembershipService $flightMembershipService;

    private readonly ProviderAircraftSubscriptionService $providerAircraftSubscriptionService;

    private readonly BillingConsistencyServicio $billingConsistencyServicio;

    private ?string $currentWebhookEventId = null;

    private ?string $currentWebhookEventType = null;

    private ?string $currentWebhookIpAddress = null;

    private ?string $currentWebhookUserAgent = null;

    private int $currentWebhookEventCreatedAt = 0;

    private ?string $currentWebhookPayloadHash = null;

    private ?string $currentWebhookMode = null;

    private ?bool $currentWebhookLivemode = null;

    private ?string $currentWebhookReviewCode = null;

    public function __construct(
        ?AircraftAvailabilityService $aircraftAvailabilityService = null,
        ?FlightMembershipService $flightMembershipService = null,
        ?ProviderAircraftSubscriptionService $providerAircraftSubscriptionService = null,
        ?BillingConsistencyServicio $billingConsistencyServicio = null,
    ) {
        $this->aircraftAvailabilityService = $aircraftAvailabilityService ?? app(AircraftAvailabilityService::class);
        $this->flightMembershipService = $flightMembershipService ?? app(FlightMembershipService::class);
        $this->providerAircraftSubscriptionService = $providerAircraftSubscriptionService ?? app(ProviderAircraftSubscriptionService::class);
        $this->billingConsistencyServicio = $billingConsistencyServicio ?? app(BillingConsistencyServicio::class);
    }

    public function handle(Request $request)
    {
        $demoEnvironment = config('financial_environment.environment') === 'demo';
        if ($demoEnvironment) {
            $identity = app(FinancialEnvironmentIdentityResolver::class)->demoIdentity();
            abort_unless($identity['verified'], 503, 'FINANCIAL_DEMO_ISOLATION_UNVERIFIED');
        }

        $payload = $request->getContent();
        $signature = (string) $request->header('Stripe-Signature');
        $secrets = $this->configuredWebhookSecrets();
        if ($demoEnvironment) {
            $secrets = array_values(array_filter($secrets, fn (array $entry): bool => $entry['mode'] === 'test'));
        }
        $liveSecretConfigured = collect($secrets)->contains(fn (array $entry) => $entry['mode'] === 'live');
        $testSecretConfigured = collect($secrets)->contains(fn (array $entry) => $entry['mode'] === 'test');

        Log::info('Stripe webhook recibido.', [
            'has_signature' => $signature !== '',
            'live_secret_configured' => $liveSecretConfigured,
            'test_secret_configured' => $testSecretConfigured,
            'payload_length' => strlen($payload),
        ]);

        $event = null;
        $verifiedMode = null;
        $lastVerificationError = null;
        $verificationErrorTypes = [];
        foreach ($secrets as $candidate) {
            try {
                $event = app(StripeWebhookSignatureVerifier::class)->constructEvent($payload, $signature, $candidate['secret']);
                $verifiedMode = $candidate['mode'];
                break;
            } catch (Throwable $exception) {
                $lastVerificationError = $exception;
                $verificationErrorTypes[] = ['mode' => $candidate['mode'], 'type' => get_class($exception)];
            }
        }
        if ($event === null || $verifiedMode === null) {
            Log::warning('Stripe webhook invalido.', [
                'verification_error_type' => $lastVerificationError ? get_class($lastVerificationError) : 'no_compatible_secret_configured',
                'verification_attempts' => $verificationErrorTypes,
                'has_signature' => $signature !== '',
                'live_secret_configured' => $liveSecretConfigured,
                'test_secret_configured' => $testSecretConfigured,
            ]);
            $this->writeAuditEntry(
                null,
                'stripe_webhook_invalid_signature',
                'reservation_payments',
                'Stripe rechazo un webhook con firma invalida.',
                ['new_values' => [
                    'result' => 'rejected',
                    'has_signature' => $signature !== '',
                    'live_secret_configured' => $liveSecretConfigured,
                    'test_secret_configured' => $testSecretConfigured,
                ]],
                $request->ip(),
                $request->userAgent(),
            );

            return response()->json([
                'success' => false,
                'message' => 'Webhook invalido',
            ], 400);
        }

        if (! is_object($event) || ! isset($event->livemode) || ! is_bool($event->livemode)) {
            Log::warning('Stripe webhook rejected because event livemode is missing or invalid.');
            return response()->json(['success' => false, 'message' => 'Webhook livemode is invalid'], 400);
        }
        $eventLivemode = $event->livemode;
        if ($eventLivemode !== ($verifiedMode === 'live')) {
            Log::warning('Stripe webhook mode mismatch.', ['event_id' => $event->id ?? null, 'verified_mode' => $verifiedMode]);
            return response()->json(['success' => false, 'message' => 'Webhook mode mismatch'], 400);
        }
        Log::info('Stripe webhook validado.', [
            'event_id' => $event->id,
            'event_type' => $event->type,
        ]);

        $this->currentWebhookEventId = (string) $event->id;
        $this->currentWebhookEventType = (string) $event->type;
        $this->currentWebhookIpAddress = $request->ip();
        $this->currentWebhookUserAgent = $request->userAgent();
        $this->currentWebhookEventCreatedAt = (int) $event->created;
        $this->currentWebhookPayloadHash = hash('sha256', $payload);
        $this->currentWebhookMode = $verifiedMode;
        $this->currentWebhookLivemode = $eventLivemode;
        $this->currentWebhookReviewCode = null;

        $stripeCreatedAtUtc = Carbon::createFromTimestamp((int) $event->created)->utc();
        $stripeCreatedAtLocal = $stripeCreatedAtUtc->copy()->setTimezone(config('app.timezone', 'UTC'));

        try {
            $inserted = DB::table('webhook_events')->insertOrIgnore([
                'provider' => 'stripe', 'event_id' => $event->id, 'event_type' => $event->type,
                'stripe_mode' => $verifiedMode,
                'product_scope' => $this->webhookProductScope($event->data->object ?? null),
                'payload' => $payload, 'stripe_created_at_utc' => $stripeCreatedAtUtc,
                'stripe_created_at_local' => $stripeCreatedAtLocal, 'status' => 'received',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 0 && ! DB::table('webhook_events')->where('provider', 'stripe')->where('event_id', $event->id)->exists()) {
                throw new RuntimeException('Stripe webhook receipt could not be persisted.');
            }

            $currentProductScope = $this->webhookProductScope($event->data->object ?? null);
            $currentPayloadHash = hash('sha256', $payload);
            DB::transaction(function () use ($event, $verifiedMode, $currentProductScope, $currentPayloadHash) {
                $eventRow = DB::table('webhook_events')->where('provider', 'stripe')
                    ->where('event_id', $event->id)->lockForUpdate()->first();
                if ($eventRow && $eventRow->status === 'processed') {
                    $this->auditWebhookAction(null, 'stripe_webhook_duplicate_ignored',
                        'Stripe ignoro un evento duplicado ya procesado.',
                        ['result' => 'ignored', 'event_status' => 'processed']);
                    return;
                }
                if ($eventRow && $eventRow->stripe_mode !== $verifiedMode) {
                    $this->currentWebhookReviewCode = 'stripe_event_scope_mismatch';
                    DB::table('webhook_events')->where('provider', 'stripe')->where('event_id', $event->id)
                        ->update(['status' => 'processed', 'processed_at' => now(), 'outcome_code' => 'stripe_event_scope_mismatch',
                            'error_message' => 'stripe_event_scope_mismatch', 'updated_at' => now()]);
                    return;
                }
                if ($eventRow && (hash('sha256', (string) $eventRow->payload) !== $currentPayloadHash
                    || ($eventRow->product_scope !== null && $eventRow->product_scope !== $currentProductScope))) {
                    $this->currentWebhookReviewCode = 'stripe_event_identity_payload_mismatch';
                    DB::table('webhook_events')->where('provider', 'stripe')->where('event_id', $event->id)
                        ->update(['status' => 'processed', 'processed_at' => now(), 'outcome_code' => 'stripe_event_identity_payload_mismatch',
                            'error_message' => 'stripe_event_identity_payload_mismatch', 'updated_at' => now()]);
                    return;
                }

                // A failed or abandoned receipt is retried under the row lock.
                match ($event->type) {
                    'checkout.session.completed' => $this->dispatchCharterOr(fn () => $this->handleCheckoutCompleted($event->data->object), $event->type, $event->data->object),
                    'checkout.session.async_payment_succeeded' => $this->dispatchCharterOr(fn () => $this->handleCheckoutCompleted($event->data->object), $event->type, $event->data->object),
                    'checkout.session.async_payment_failed' => $this->dispatchCharterOr(fn () => $this->handleCheckoutCompleted($event->data->object), $event->type, $event->data->object),
                    'checkout.session.expired' => $this->dispatchCharterOr(fn () => $this->handleCheckoutExpired($event->data->object), $event->type, $event->data->object),
                    'payment_intent.succeeded' => $this->dispatchCharterOr(fn () => $this->handlePaymentIntentSucceeded($event->data->object), $event->type, $event->data->object),
                    'payment_intent.payment_failed' => $this->dispatchCharterOr(fn () => $this->handlePaymentFailed($event->data->object), $event->type, $event->data->object),
                    'payment_intent.canceled' => $this->dispatchCharterOr(fn () => $this->handlePaymentCanceled($event->data->object), $event->type, $event->data->object),
                    'payment_intent.processing', 'payment_intent.requires_action' => $this->dispatchCharterOr(fn () => $this->handleEmptyLegPaymentIntentState($event->data->object, $event->type), $event->type, $event->data->object),
                    'charge.refunded' => $this->dispatchCharterOr(fn () => $this->handleChargeRefunded($event->data->object), $event->type, $event->data->object),
                    'refund.updated', 'refund.failed' => $this->dispatchCharterOr(fn () => $this->handleRefundUpdated($event->data->object, $event->type), $event->type, $event->data->object),
                    'invoice.payment_succeeded', 'invoice.paid' => $this->dispatchLegacyBillingEvent(
                        fn () => $this->handleInvoicePaid($event->data->object), $event->type, $event->data->object),
                    'invoice.payment_failed' => $this->dispatchLegacyBillingEvent(
                        fn () => $this->handleInvoicePaymentFailed($event->data->object), $event->type, $event->data->object),
                    'customer.subscription.updated' => $this->dispatchLegacyBillingEvent(
                        fn () => $this->handleCustomerSubscriptionUpdated($event->data->object), $event->type, $event->data->object),
                    'customer.subscription.deleted' => $this->dispatchLegacyBillingEvent(
                        fn () => $this->handleCustomerSubscriptionDeleted($event->data->object), $event->type, $event->data->object),
                    default => $this->recordUnclassifiedWebhook((string) $event->type, $event->data->object ?? null),
                };

                DB::table('webhook_events')->where('provider', 'stripe')->where('event_id', $event->id)
                    ->update(['status' => 'processed', 'processed_at' => now(), 'updated_at' => now(),
                        'error_message' => $this->currentWebhookReviewCode,
                        'outcome_code' => $this->currentWebhookReviewCode ?: 'processed']);
            });
        } catch (Throwable $exception) {
            Log::error('Stripe webhook fallo al procesarse.', [
                'event_id' => $event->id,
                'event_type' => $event->type,
                'exception_type' => get_class($exception),
            ]);
            DB::table('webhook_events')
                ->where('provider', 'stripe')
                ->where('event_id', $event->id)
                ->update([
                    'status' => 'failed',
                    'error_message' => 'stripe_webhook_processing_failed',
                    'updated_at' => now(),
                ]);

            throw $exception;
        }

        return response()->json(['success' => true, 'received' => true]);
    }

    private function dispatchCharterOr(callable $fallback, string $eventType, object $object): void
    {
        if (app(\App\Servicios\Pagos\CharterPaymentWebhookService::class)
            ->handle($eventType, $object, $this->currentWebhookEventId,
                (string) $this->currentWebhookMode, $this->currentWebhookLivemode)) {
            return;
        }

        if ($this->isEmptyLegEvent($eventType, $object, (string) $this->currentWebhookMode)) {
            $fallback();
            return;
        }

        if ($this->currentWebhookMode === 'test') {
            $this->recordUnclassifiedWebhook($eventType, $object);
            return;
        }

        // Preserve existing LIVE billing handlers for their established event
        // types. Charter signals are consumed above even when their identity is
        // contradictory, so a failed Charter validation cannot fall through.
        $fallback();
    }

    private function webhookProductScope(?object $object): string
    {
        if (! $object) return 'review';
        $metadata = $this->extractMetadata($object);
        if (($metadata['domain'] ?? null) === 'empty_leg') return 'empty_legs';
        if (($metadata['financial_product'] ?? null) === 'charter_reservation'
            || in_array(($metadata['billing_context'] ?? null), ['charter', 'charter_reservation'], true)) return 'charter';
        return str_starts_with((string) ($metadata['billing_context'] ?? ''), 'billing') ? 'billing' : 'review';
    }

    private function dispatchLegacyBillingEvent(callable $fallback, string $eventType, object $object): void
    {
        if ($this->currentWebhookMode === 'live') {
            $fallback();
            return;
        }

        $this->recordUnclassifiedWebhook($eventType, $object);
    }

    private function isEmptyLegEvent(string $type, object $object, string $mode): bool
    {
        $metadata = $this->extractMetadata($object);

        if (str_starts_with($type, 'payment_intent.') && ($metadata['domain'] ?? null) === 'empty_leg') {
            return true;
        }
        if (in_array($type, ['refund.updated', 'refund.failed'], true)
            && ($metadata['domain'] ?? null) === 'empty_leg' && filled($metadata['empty_leg_refund_id'] ?? null)) {
            return true;
        }
        if (str_starts_with($type, 'payment_intent.')) {
            $intentId = trim((string) ($object->id ?? ''));
            if ($intentId !== '' && \App\Modelos\EmptyLegPaymentAttempt::query()
                ->where('stripe_payment_intent_id', $intentId)->where('stripe_mode', $mode)
                ->where('financial_scope', $mode)->exists()) {
                return true;
            }
        }
        if ($type === 'charge.refunded') {
            $paymentIntentId = trim((string) ($object->payment_intent ?? ''));
            return $paymentIntentId !== '' && \App\Modelos\EmptyLegPaymentAttempt::query()
                ->where('stripe_payment_intent_id', $paymentIntentId)
                ->where('stripe_mode', $mode)->where('financial_scope', $mode)->exists();
        }

        return false;
    }

    /** @return list<array{secret:string,mode:string}> */
    private function configuredWebhookSecrets(): array
    {
        $candidates = [];
        $standardSecret = (string) config('services.stripe.webhook_secret');
        $standardMode = strtolower(trim((string) config('services.stripe.webhook_secret_mode')));
        $standardKeyMode = $this->stripeKeyMode((string) config('services.stripe.secret'));
        if ($standardSecret !== '' && in_array($standardMode, ['test', 'live'], true)
            && $standardKeyMode === $standardMode) {
            $candidates[] = ['secret' => $standardSecret, 'mode' => $standardMode];
        }

        $testSecret = (string) config('services.stripe.test_webhook_secret');
        $testMode = strtolower(trim((string) config('services.stripe.test_webhook_secret_mode')));
        if ($testSecret !== '' && $testMode === 'test') {
            $candidates[] = ['secret' => $testSecret, 'mode' => 'test'];
        }

        return $candidates;
    }

    private function stripeKeyMode(string $key): ?string
    {
        if (preg_match('/^(?:sk|rk)_(test|live)_[A-Za-z0-9_]+$/', $key, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function recordUnclassifiedWebhook(string $eventType, mixed $object): void
    {
        $this->currentWebhookReviewCode = 'stripe_event_unclassified_review_required';
        $this->auditWebhookAction(null, 'stripe_webhook_unclassified_review',
            'Stripe envio un evento que no pudo asociarse de forma inequívoca con un producto financiero.', [
                'mode' => $this->currentWebhookMode,
                'event_type' => $eventType,
                'object_id' => is_object($object) ? (string) ($object->id ?? '') : null,
                'result' => 'review_required',
            ]);
    }

    private function handleCheckoutCompleted(object $session): void
    {
        $metadata = $this->extractMetadata($session);
        $context = $metadata['billing_context'] ?? $metadata['context'] ?? null;

        if ($this->flightMembershipService->isFlightMembershipContext($metadata, (string) ($session->subscription ?? ''), (string) ($session->id ?? ''))) {
            $this->handleFlightMembershipCheckoutCompleted($session, $metadata);

            return;
        }

        if ($context === 'client_access_subscription') {
            $this->handleClientAccessSubscriptionCheckoutCompleted($session, $metadata);

            return;
        }

        if ($context === 'client_access') {
            $this->handleClientAccessCheckoutCompleted($session, $metadata);

            return;
        }

        if ($context === 'provider_aircraft_subscription') {
            $this->handleAircraftBillingCheckoutCompleted($session, $metadata);

            return;
        }

        if ($context === 'client_subscription') {
            $this->handleClientSubscriptionCheckoutCompleted($session, $metadata);

            return;
        }

        // Checkout completion can precede settlement for asynchronous payment methods.
        if (($session->payment_status ?? '') !== 'paid') {
            return;
        }

        $flightRequestId = (int) ($session->metadata->flight_request_id ?? 0);
        Log::info('Stripe checkout.session.completed recibido.', [
            'checkout_session_id' => (string) ($session->id ?? ''),
            'payment_intent_id' => (string) ($session->payment_intent ?? ''),
            'flight_request_id' => $flightRequestId,
            'metadata' => $metadata,
        ]);
        if (! $flightRequestId) {
            Log::warning('Stripe checkout.session.completed sin flight_request_id.', [
                'checkout_session_id' => (string) ($session->id ?? ''),
            ]);
            $this->auditWebhookAction(
                null,
                'stripe_webhook_invalid_metadata',
                'Stripe envio un checkout completado sin metadata valida de reserva.',
                [
                    'checkout_session_id' => (string) ($session->id ?? ''),
                    'payment_intent_id' => (string) ($session->payment_intent ?? ''),
                    'result' => 'ignored',
                ],
            );

            return;
        }

        $flightRequest = SolicitudVuelo::find($flightRequestId);
        if (! $flightRequest) {
            Log::warning('Stripe checkout.session.completed sin flight request encontrada.', [
                'checkout_session_id' => (string) ($session->id ?? ''),
                'payment_intent_id' => (string) ($session->payment_intent ?? ''),
                'flight_request_id' => $flightRequestId,
            ]);
            $this->auditWebhookAction(
                null,
                'stripe_webhook_invalid_metadata',
                'Stripe envio un checkout completado para una solicitud inexistente.',
                [
                    'checkout_session_id' => (string) ($session->id ?? ''),
                    'payment_intent_id' => (string) ($session->payment_intent ?? ''),
                    'flight_request_id' => $flightRequestId,
                    'result' => 'ignored',
                ],
            );

            return;
        }

        $reservation = $flightRequest->reservation()->latest('id')->first();
        $expectedAmount = (int) round(((float) data_get(
            $reservation?->commercial_snapshot,
            'total_amount',
            $reservation?->total_amount ?? 0,
        )) * 100);
        $expectedCurrency = strtolower((string) (
            data_get($reservation?->commercial_snapshot, 'currency')
            ?? $reservation?->currency
            ?? $flightRequest->currency
            ?? 'USD'
        ));
        $receivedClientId = (int) ($session->metadata->client_id ?? 0);
        $mismatch = ! $reservation
            || $expectedAmount <= 0
            || (int) ($session->amount_total ?? 0) !== $expectedAmount
            || strtolower((string) ($session->currency ?? '')) !== $expectedCurrency
            || ($receivedClientId > 0 && $receivedClientId !== (int) $flightRequest->client_id);

        if ($mismatch) {
            $this->auditWebhookAction(
                (int) $flightRequest->client_id,
                'stripe_webhook_commercial_mismatch',
                'Stripe envio un pago que no coincide con el snapshot comercial.',
                [
                    'flight_request_id' => $flightRequest->id,
                    'reservation_id' => $reservation?->id,
                    'expected_amount' => $expectedAmount,
                    'received_amount' => (int) ($session->amount_total ?? 0),
                    'expected_currency' => $expectedCurrency,
                    'received_currency' => strtolower((string) ($session->currency ?? '')),
                    'result' => 'rejected',
                ],
            );

            return;
        }

        if (
            in_array(strtolower((string) $flightRequest->status), ['cancelled', 'canceled'], true)
            || in_array(strtolower((string) $reservation->status), ['cancelled', 'canceled'], true)
        ) {
            Pago::updateOrCreate(
                [
                    'reservation_id' => $reservation->id,
                    'flight_request_id' => $flightRequest->id,
                    'provider' => 'stripe',
                    'payment_type' => 'reservation',
                ],
                [
                    'user_id' => $flightRequest->client_id,
                    'amount' => ((int) ($session->amount_total ?? 0)) / 100,
                    'currency' => strtoupper((string) ($session->currency ?? $flightRequest->currency ?? 'USD')),
                    'transaction_reference' => (string) ($session->payment_intent ?? $session->id),
                    'stripe_checkout_session_id' => $session->id,
                    'stripe_payment_intent_id' => $session->payment_intent ?? null,
                    'status' => 'paid',
                    'paid_at' => now(),
                    'gateway_response' => json_decode(json_encode($session), true),
                ],
            );

            $this->auditWebhookAction(
                (int) $flightRequest->client_id,
                'stripe_webhook_payment_received_after_cancellation',
                'Stripe confirmó un pago después de la cancelación; se conservó la evidencia financiera sin reactivar la operación.',
                [
                    'flight_request_id' => $flightRequest->id,
                    'reservation_id' => $reservation->id,
                    'checkout_session_id' => (string) ($session->id ?? ''),
                    'result' => 'recorded_without_reactivation',
                ],
            );

            return;
        }

        $paymentResult = DB::transaction(function () use ($flightRequest, $reservation, $session) {
            if ($reservation) {
                try {
                    $this->aircraftAvailabilityService->blockAircraftForPaidReservation(
                        $reservation->fresh(['flightRequest.legs', 'legs']),
                    );
                } catch (Throwable $availabilityException) {
                    $amountMinor = max(0, (int) ($session->amount_total ?? 0));
                    $currency = strtoupper((string) ($session->currency ?? $reservation->currency ?? 'USD'));
                    $externalReference = (string) ($session->payment_intent ?? $session->id);
                    Pago::updateOrCreate(
                        ['reservation_id' => $reservation->id, 'flight_request_id' => $flightRequest->id,
                            'provider' => 'stripe', 'payment_type' => 'reservation'],
                        ['user_id' => $flightRequest->client_id, 'amount' => $amountMinor / 100, 'currency' => $currency,
                            'transaction_reference' => $externalReference, 'stripe_checkout_session_id' => $session->id,
                            'stripe_payment_intent_id' => $session->payment_intent ?? null, 'status' => 'paid', 'paid_at' => now(),
                            'failure_reason' => 'charter_payment_received_availability_conflict',
                            'gateway_response' => json_decode(json_encode($session), true)],
                    );
                    $reservation->update(['status' => 'payment_review_required']);
                    $flightRequest->update(['payment_method' => 'stripe_checkout', 'payment_status' => 'paid',
                        'stripe_checkout_session_id' => $session->id, 'stripe_payment_intent_id' => $session->payment_intent ?? null,
                        'workflow_status' => 'payment_review_required', 'status' => 'payment_review_required']);
                    DB::table('charter_payment_exceptions')->updateOrInsert(
                        ['stripe_payment_intent_id' => $externalReference],
                        ['reservation_id' => $reservation->id, 'flight_request_id' => $flightRequest->id,
                            'amount_minor' => $amountMinor, 'currency' => $currency, 'status' => 'open',
                            'code' => 'aircraft_availability_conflict_after_external_payment',
                            'details' => json_encode(['checkout_session_id' => (string) $session->id,
                                'exception_class' => get_class($availabilityException),
                                'message' => mb_substr($availabilityException->getMessage(), 0, 500),
                                'result' => 'payment_recorded_without_operational_confirmation']),
                            'updated_at' => now(), 'created_at' => now()],
                    );
                    Log::critical('Charter Checkout payment received but aircraft availability could not be confirmed.', [
                        'checkout_session_id' => (string) $session->id, 'payment_intent_id' => $session->payment_intent ?? null,
                        'reservation_id' => $reservation->id, 'flight_request_id' => $flightRequest->id,
                    ]);

                    return 'availability_review_required';
                }
            }

            app(ProviderFlightNotificationService::class)
                ->updateConfirmedPayment($flightRequest, [
                    'payment_method' => 'stripe_checkout',
                    'payment_status' => 'paid',
                    'stripe_checkout_session_id' => $session->id,
                    'stripe_payment_intent_id' => $session->payment_intent ?? null,
                    'workflow_status' => 'pago confirmado',
                    'status' => 'payment_confirmed',
                ], $reservation);

            if ($reservation) {
                $reservation->update([
                    'status' => 'paid',
                ]);
            }

            Pago::updateOrCreate(
                [
                    'reservation_id' => $reservation?->id,
                    'flight_request_id' => $flightRequest->id,
                    'provider' => 'stripe',
                    'payment_type' => 'reservation',
                ],
                [
                    'user_id' => $flightRequest->client_id,
                    'amount' => ((int) ($session->amount_total ?? 0)) / 100,
                    'currency' => strtoupper((string) ($session->currency ?? $flightRequest->currency ?? 'USD')),
                    'transaction_reference' => $session->id,
                    'stripe_checkout_session_id' => $session->id,
                    'stripe_payment_intent_id' => $session->payment_intent ?? null,
                    'status' => 'paid',
                    'paid_at' => now(),
                    'failure_reason' => null,
                    'gateway_response' => json_decode(json_encode($session), true),
                ],
            );

            if ($reservation) {
                $this->flightMembershipService->consumeBenefitsForReservation($reservation->fresh(['quote.flightRequest', 'quote.aircraft', 'client']));
            }

            return 'confirmed';
        });

        if ($paymentResult === 'availability_review_required') {
            $this->auditWebhookAction((int) $flightRequest->client_id, 'charter_payment_availability_conflict',
                'El pago Charter de Checkout se conservó; la aeronave perdió disponibilidad y la excepción queda abierta.',
                ['flight_request_id' => $flightRequest->id, 'reservation_id' => $reservation->id,
                    'checkout_session_id' => (string) $session->id, 'payment_intent_id' => (string) ($session->payment_intent ?? ''),
                    'amount_minor' => (int) ($session->amount_total ?? 0), 'currency' => strtoupper((string) ($session->currency ?? 'USD')),
                    'result' => 'recorded_review_required']);

            return;
        }

        Log::info('Stripe checkout.session.completed actualizo reserva.', [
            'checkout_session_id' => (string) ($session->id ?? ''),
            'payment_intent_id' => (string) ($session->payment_intent ?? ''),
            'flight_request_id' => $flightRequestId,
            'reservation_id' => $flightRequest->reservation()->latest('id')->value('id'),
            'payment_status' => 'paid',
            'booking_status' => 'paid',
            'status' => 'paid',
        ]);

        $this->auditWebhookAction(
            (int) $flightRequest->client_id,
            'stripe_webhook_payment_confirmed',
            'Stripe confirmo el pago de una reserva de cliente via checkout.session.completed.',
            [
                'flight_request_id' => $flightRequestId,
                'reservation_id' => $flightRequest->reservation()->latest('id')->value('id'),
                'checkout_session_id' => (string) ($session->id ?? ''),
                'payment_intent_id' => (string) ($session->payment_intent ?? ''),
                'payment_status' => 'paid',
                'reservation_status' => 'paid',
                'result' => 'applied',
            ],
        );
    }

    private function handleCheckoutExpired(object $session): void
    {
        $metadata = $this->extractMetadata($session);
        $context = $metadata['billing_context'] ?? null;

        if ($context === 'client_access_subscription') {
            $payment = $this->findAccessPaymentForSubscription(
                userId: (int) ($metadata['user_id'] ?? 0),
                providerSubscriptionId: (string) ($session->subscription ?? ''),
                providerCheckoutId: (string) ($session->id ?? ''),
                accessPaymentId: (int) ($metadata['access_payment_id'] ?? 0),
                billingPlanId: (int) ($metadata['billing_plan_id'] ?? 0),
                planCode: (string) ($metadata['plan_code'] ?? ''),
            );

            if ($payment && $this->accessPaymentStatusPrecedence((string) $payment->status) < $this->accessPaymentStatusPrecedence('paid')) {
                $gatewayResponse = is_array($payment->gateway_response) ? $payment->gateway_response : [];
                $gatewayResponse['checkout_expired'] = json_decode(json_encode($session), true);
                $payment->update([
                    'status' => 'cancelled',
                    'gateway_response' => $gatewayResponse,
                ]);

                $user = $payment->user;
                $nextAccessStatus = $user?->has_paid_access
                    ? $user->access_status
                    : (((int) ($user?->free_quotes_used ?? 0) >= max((int) ($user?->free_quote_limit ?? 1), 1))
                        ? 'trial_used'
                        : 'trial_active');

                DB::table('users')->where('id', $payment->user_id)->update([
                    'access_status' => $nextAccessStatus,
                    'updated_at' => now(),
                ]);
            }

            return;
        }

        if ($context === 'client_access') {
            AccessPayment::query()
                ->where('id', (int) ($metadata['access_payment_id'] ?? 0))
                ->orWhere('provider_checkout_id', (string) ($session->id ?? ''))
                ->update(['status' => 'cancelled']);

            return;
        }

        if ($context === 'provider_aircraft_subscription') {
            AircraftBillingPayment::query()
                ->where('id', (int) ($metadata['aircraft_billing_payment_id'] ?? 0))
                ->orWhere('provider_checkout_id', (string) ($session->id ?? ''))
                ->update(['status' => 'cancelled']);

            return;
        }

        if ($context === 'client_subscription') {
            Suscripcion::query()
                ->where('id', (int) ($metadata['subscription_record_id'] ?? 0))
                ->orWhere('provider_subscription_id', (string) ($session->subscription ?? ''))
                ->update([
                    'status' => 'cancelled',
                    'payment_status' => 'cancelled',
                    'cancelled_at' => now(),
                ]);

            return;
        }

        $this->markFlightRequestPaymentFailure(
            checkoutSessionId: (string) ($session->id ?? ''),
            paymentIntentId: null,
            flightRequestId: (int) ($session->metadata->flight_request_id ?? 0),
            status: 'cancelled',
            paymentStatus: 'cancelled',
            reason: 'Checkout expirado.',
        );
    }

    private function handlePaymentIntentSucceeded(object $paymentIntent): void
    {
        $metadata = $this->extractMetadata($paymentIntent);
        if (($metadata['domain'] ?? null) === 'empty_leg') {
            app(EmptyLegPaymentWebhookService::class)->applyIntent(
                $paymentIntent, 'payment_intent.succeeded', $this->currentWebhookEventId,
                $this->currentWebhookEventCreatedAt, 'webhook', $this->currentWebhookPayloadHash, $this->currentWebhookLivemode,
            );

            return;
        }
        $context = $metadata['billing_context'] ?? $metadata['context'] ?? null;

        if ($context === 'client_access') {
            $this->markAccessPaymentPaid(
                accessPaymentId: (int) ($metadata['access_payment_id'] ?? 0),
                providerPaymentId: (string) ($paymentIntent->id ?? ''),
                gatewayPayload: json_decode(json_encode($paymentIntent), true),
            );

            return;
        }

        $flightRequestId = (int) ($paymentIntent->metadata->flight_request_id ?? 0);
        Log::info('Stripe payment_intent.succeeded recibido.', [
            'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
            'checkout_session_id' => (string) ($metadata['checkout_session_id'] ?? ''),
            'flight_request_id' => $flightRequestId,
            'metadata' => $metadata,
        ]);
        if (! $flightRequestId) {
            Log::warning('Stripe payment_intent.succeeded sin flight_request_id.', [
                'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
            ]);
            $this->auditWebhookAction(
                null,
                'stripe_webhook_invalid_metadata',
                'Stripe envio un payment_intent exitoso sin metadata valida de reserva.',
                [
                    'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
                    'result' => 'ignored',
                ],
            );

            return;
        }

        $flightRequest = SolicitudVuelo::find($flightRequestId);
        if (! $flightRequest) {
            Log::warning('Stripe payment_intent.succeeded sin flight request encontrada.', [
                'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
                'flight_request_id' => $flightRequestId,
            ]);
            $this->auditWebhookAction(
                null,
                'stripe_webhook_invalid_metadata',
                'Stripe envio un payment_intent exitoso para una solicitud inexistente.',
                [
                    'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
                    'flight_request_id' => $flightRequestId,
                    'result' => 'ignored',
                ],
            );

            return;
        }

        $reservation = $flightRequest->reservation()->latest('id')->first();
        $expectedAmount = (int) round(((float) data_get(
            $reservation?->commercial_snapshot,
            'total_amount',
            $reservation?->total_amount ?? 0,
        )) * 100);
        $expectedCurrency = strtolower((string) (
            data_get($reservation?->commercial_snapshot, 'currency')
            ?? $reservation?->currency
            ?? $flightRequest->currency
            ?? 'USD'
        ));
        $receivedClientId = (int) ($paymentIntent->metadata->client_id ?? 0);
        if (
            ! $reservation
            || $expectedAmount <= 0
            || (int) ($paymentIntent->amount ?? 0) !== $expectedAmount
            || strtolower((string) ($paymentIntent->currency ?? '')) !== $expectedCurrency
            || ($receivedClientId > 0 && $receivedClientId !== (int) $flightRequest->client_id)
        ) {
            $this->auditWebhookAction(
                (int) $flightRequest->client_id,
                'stripe_webhook_commercial_mismatch',
                'Stripe envio un payment intent que no coincide con el snapshot comercial.',
                [
                    'flight_request_id' => $flightRequest->id,
                    'reservation_id' => $reservation?->id,
                    'expected_amount' => $expectedAmount,
                    'received_amount' => (int) ($paymentIntent->amount ?? 0),
                    'expected_currency' => $expectedCurrency,
                    'received_currency' => strtolower((string) ($paymentIntent->currency ?? '')),
                    'result' => 'rejected',
                ],
            );

            return;
        }

        if (
            in_array(strtolower((string) $flightRequest->status), ['cancelled', 'canceled'], true)
            || in_array(strtolower((string) $reservation->status), ['cancelled', 'canceled'], true)
        ) {
            Pago::updateOrCreate(
                [
                    'reservation_id' => $reservation->id,
                    'flight_request_id' => $flightRequest->id,
                    'provider' => 'stripe',
                    'payment_type' => 'reservation',
                ],
                [
                    'user_id' => $flightRequest->client_id,
                    'amount' => ((int) ($paymentIntent->amount ?? 0)) / 100,
                    'currency' => strtoupper((string) ($paymentIntent->currency ?? $flightRequest->currency ?? 'USD')),
                    'transaction_reference' => $paymentIntent->id,
                    'stripe_payment_intent_id' => $paymentIntent->id,
                    'status' => 'paid',
                    'paid_at' => now(),
                    'gateway_response' => json_decode(json_encode($paymentIntent), true),
                ],
            );

            $this->auditWebhookAction(
                (int) $flightRequest->client_id,
                'stripe_webhook_payment_received_after_cancellation',
                'Stripe confirmó un pago después de la cancelación; se conservó la evidencia financiera sin reactivar la operación.',
                [
                    'flight_request_id' => $flightRequest->id,
                    'reservation_id' => $reservation->id,
                    'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
                    'result' => 'recorded_without_reactivation',
                ],
            );

            return;
        }

        $paymentResult = DB::transaction(function () use ($flightRequest, $reservation, $paymentIntent) {
            if ($reservation) {
                try {
                    $this->aircraftAvailabilityService->blockAircraftForPaidReservation(
                        $reservation->fresh(['flightRequest.legs', 'legs']),
                    );
                } catch (Throwable $availabilityException) {
                    // Stripe has already received the money: preserve it and create a durable manual-review obligation.
                    $amountMinor = max(0, (int) ($paymentIntent->amount_received ?? $paymentIntent->amount ?? 0));
                    $currency = strtoupper((string) ($paymentIntent->currency ?? $reservation->currency ?? 'USD'));
                    Pago::updateOrCreate(
                        ['reservation_id' => $reservation->id, 'flight_request_id' => $flightRequest->id,
                            'provider' => 'stripe', 'payment_type' => 'reservation'],
                        ['user_id' => $flightRequest->client_id, 'amount' => $amountMinor / 100, 'currency' => $currency,
                            'transaction_reference' => $paymentIntent->id, 'stripe_payment_intent_id' => $paymentIntent->id,
                            'status' => 'paid', 'paid_at' => now(), 'failure_reason' => 'charter_payment_received_availability_conflict',
                            'gateway_response' => json_decode(json_encode($paymentIntent), true)],
                    );
                    $reservation->update(['status' => 'payment_review_required']);
                    $flightRequest->update(['payment_method' => 'card', 'payment_status' => 'paid',
                        'stripe_payment_intent_id' => $paymentIntent->id, 'workflow_status' => 'payment_review_required',
                        'status' => 'payment_review_required']);
                    DB::table('charter_payment_exceptions')->updateOrInsert(
                        ['stripe_payment_intent_id' => (string) $paymentIntent->id],
                        ['reservation_id' => $reservation->id, 'flight_request_id' => $flightRequest->id,
                            'amount_minor' => $amountMinor, 'currency' => $currency, 'status' => 'open',
                            'code' => 'aircraft_availability_conflict_after_external_payment',
                            'details' => json_encode(['exception_class' => get_class($availabilityException),
                                'message' => mb_substr($availabilityException->getMessage(), 0, 500),
                                'result' => 'payment_recorded_without_operational_confirmation']),
                            'updated_at' => now(), 'created_at' => now()],
                    );
                    Log::critical('Charter payment received but aircraft availability could not be confirmed.', [
                        'payment_intent_id' => (string) $paymentIntent->id, 'reservation_id' => $reservation->id,
                        'flight_request_id' => $flightRequest->id, 'exception' => get_class($availabilityException),
                    ]);

                    return 'availability_review_required';
                }
            }
            $checkoutSessionId = $this->resolveCheckoutSessionIdFromGatewayPayload(
                $paymentIntent,
                $flightRequest,
                $reservation,
            );

            app(ProviderFlightNotificationService::class)
                ->updateConfirmedPayment($flightRequest, [
                    'payment_method' => 'card',
                    'payment_status' => 'paid',
                    'stripe_checkout_session_id' => $checkoutSessionId ?: $flightRequest->stripe_checkout_session_id,
                    'stripe_payment_intent_id' => $paymentIntent->id,
                    'workflow_status' => 'pago confirmado',
                    'status' => 'payment_confirmed',
                ], $reservation);

            if ($reservation) {
                $reservation->update([
                    'status' => 'paid',
                ]);
            }

            Pago::updateOrCreate(
                [
                    'reservation_id' => $reservation?->id,
                    'flight_request_id' => $flightRequest->id,
                    'provider' => 'stripe',
                    'payment_type' => 'reservation',
                ],
                [
                    'user_id' => $flightRequest->client_id,
                    'amount' => ((int) ($paymentIntent->amount ?? 0)) / 100,
                    'currency' => strtoupper((string) ($paymentIntent->currency ?? $flightRequest->currency ?? 'USD')),
                    'transaction_reference' => $paymentIntent->id,
                    'stripe_checkout_session_id' => $checkoutSessionId ?: null,
                    'stripe_payment_intent_id' => $paymentIntent->id,
                    'status' => 'paid',
                    'paid_at' => now(),
                    'failure_reason' => null,
                    'gateway_response' => json_decode(json_encode($paymentIntent), true),
                ],
            );

            if ($reservation) {
                $this->flightMembershipService->consumeBenefitsForReservation($reservation->fresh(['quote.flightRequest', 'quote.aircraft', 'client']));
            }

            return 'confirmed';
        });

        if ($paymentResult === 'availability_review_required') {
            $this->auditWebhookAction((int) $flightRequest->client_id, 'charter_payment_availability_conflict',
                'El pago Charter se conservó, pero la aeronave perdió disponibilidad; requiere conciliación manual sin política de devolución automática.',
                ['flight_request_id' => $flightRequest->id, 'reservation_id' => $reservation->id,
                    'payment_intent_id' => (string) $paymentIntent->id, 'amount_minor' => (int) ($paymentIntent->amount_received ?? $paymentIntent->amount ?? 0),
                    'currency' => strtoupper((string) ($paymentIntent->currency ?? 'USD')), 'result' => 'recorded_review_required']);

            return;
        }

        Log::info('Stripe payment_intent.succeeded actualizo reserva.', [
            'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
            'flight_request_id' => $flightRequestId,
            'reservation_id' => $flightRequest->reservation()->latest('id')->value('id'),
            'payment_status' => 'paid',
            'booking_status' => 'paid',
            'status' => 'paid',
        ]);

        $this->auditWebhookAction(
            (int) $flightRequest->client_id,
            'stripe_webhook_payment_confirmed',
            'Stripe confirmo el pago de una reserva de cliente via payment_intent.succeeded.',
            [
                'flight_request_id' => $flightRequestId,
                'reservation_id' => $flightRequest->reservation()->latest('id')->value('id'),
                'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
                'checkout_session_id' => (string) ($metadata['checkout_session_id'] ?? ''),
                'payment_status' => 'paid',
                'reservation_status' => 'paid',
                'result' => 'applied',
            ],
        );
    }

    private function handlePaymentFailed(object $paymentIntent): void
    {
        $metadata = $this->extractMetadata($paymentIntent);
        if (($metadata['domain'] ?? null) === 'empty_leg') {
            app(EmptyLegPaymentWebhookService::class)->applyIntent(
                $paymentIntent, 'payment_intent.payment_failed', $this->currentWebhookEventId,
                $this->currentWebhookEventCreatedAt, 'webhook', $this->currentWebhookPayloadHash, $this->currentWebhookLivemode,
            );

            return;
        }
        $context = $metadata['billing_context'] ?? null;
        $message = $paymentIntent->last_payment_error->message ?? 'Pago rechazado por Stripe.';
        Log::warning('Stripe payment_intent.payment_failed recibido.', [
            'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
            'checkout_session_id' => (string) ($metadata['checkout_session_id'] ?? ''),
            'flight_request_id' => (int) ($paymentIntent->metadata->flight_request_id ?? 0),
            'message' => (string) $message,
        ]);

        if ($context === 'client_access') {
            $this->markAccessPaymentFailed((int) ($metadata['access_payment_id'] ?? 0), (string) $message);

            return;
        }

        $flightRequestId = (int) ($paymentIntent->metadata->flight_request_id ?? 0);
        $this->markFlightRequestPaymentFailure(
            checkoutSessionId: '',
            paymentIntentId: (string) ($paymentIntent->id ?? ''),
            flightRequestId: $flightRequestId,
            status: 'failed',
            paymentStatus: 'failed',
            reason: (string) $message,
        );
    }

    private function resolveCheckoutSessionIdFromGatewayPayload(
        object $paymentIntent,
        SolicitudVuelo $flightRequest,
        mixed $reservation = null,
    ): string {
        $metadata = $this->extractMetadata($paymentIntent);
        $fromMetadata = trim((string) ($metadata['checkout_session_id'] ?? ''));
        if ($fromMetadata !== '') {
            return $fromMetadata;
        }

        $payment = Pago::query()
            ->where('provider', 'stripe')
            ->where(function ($query) use ($paymentIntent, $flightRequest, $reservation) {
                $query->where('stripe_payment_intent_id', (string) ($paymentIntent->id ?? ''))
                    ->orWhere('transaction_reference', (string) ($paymentIntent->id ?? ''));

                if ($flightRequest->id) {
                    $query->orWhere('flight_request_id', $flightRequest->id);
                }

                if ($reservation?->id) {
                    $query->orWhere('reservation_id', $reservation->id);
                }
            })
            ->latest('id')
            ->first();

        return trim((string) ($payment?->stripe_checkout_session_id ?? $flightRequest->stripe_checkout_session_id ?? ''));
    }

    private function handlePaymentCanceled(object $paymentIntent): void
    {
        $metadata = $this->extractMetadata($paymentIntent);
        if (($metadata['domain'] ?? null) === 'empty_leg') {
            app(EmptyLegPaymentWebhookService::class)->applyIntent(
                $paymentIntent, 'payment_intent.canceled', $this->currentWebhookEventId,
                $this->currentWebhookEventCreatedAt, 'webhook', $this->currentWebhookPayloadHash, $this->currentWebhookLivemode,
            );

            return;
        }
        if (($metadata['billing_context'] ?? null) === 'client_access') {
            $this->markAccessPaymentFailed((int) ($metadata['access_payment_id'] ?? 0), 'PaymentIntent cancelado.');

            return;
        }

        $this->markFlightRequestPaymentFailure(
            checkoutSessionId: '',
            paymentIntentId: (string) ($paymentIntent->id ?? ''),
            flightRequestId: (int) ($paymentIntent->metadata->flight_request_id ?? 0),
            status: 'cancelled',
            paymentStatus: 'cancelled',
            reason: 'PaymentIntent cancelado.',
        );
    }

    private function handleChargeRefunded(object $charge): void
    {
        if (app(EmptyLegPaymentWebhookService::class)->applyChargeRefunded(
            $charge, $this->currentWebhookEventId, $this->currentWebhookEventType ?? 'charge.refunded',
            $this->currentWebhookPayloadHash, $this->currentWebhookLivemode,
        )) {
            return;
        }
        $metadata = $this->extractMetadata($charge);
        if (($metadata['billing_context'] ?? null) === 'client_access') {
            return;
        }

        $flightRequestId = (int) ($metadata['flight_request_id'] ?? 0);
        $refundedAmount = ((int) ($charge->amount_refunded ?? 0)) / 100;
        $originalAmount = ((int) ($charge->amount ?? 0)) / 100;
        $isPartialRefund = $refundedAmount > 0 && $originalAmount > 0 && $refundedAmount < $originalAmount;

        if ($isPartialRefund) {
            $clientId = SolicitudVuelo::query()
                ->whereKey($flightRequestId)
                ->value('client_id');

            $this->auditWebhookAction(
                userId: (int) ($clientId ?? 0),
                action: 'stripe_webhook_partial_refund_ignored',
                description: 'Stripe reporto un reembolso parcial fuera de alcance para reservas cliente.',
                newValues: [
                    'payment_intent_id' => (string) ($charge->payment_intent ?? ''),
                    'flight_request_id' => $flightRequestId,
                    'amount_refunded' => $refundedAmount,
                    'amount' => $originalAmount,
                    'result' => 'ignored',
                ],
            );

            return;
        }

        $this->markFlightRequestPaymentFailure(
            checkoutSessionId: '',
            paymentIntentId: (string) ($charge->payment_intent ?? ''),
            flightRequestId: $flightRequestId,
            status: 'refunded',
            paymentStatus: 'refunded',
            reason: 'Pago reembolsado en Stripe.',
        );
    }

    private function handleEmptyLegPaymentIntentState(object $paymentIntent, string $eventType): void
    {
        if (($this->extractMetadata($paymentIntent)['domain'] ?? null) !== 'empty_leg') {
            return;
        }

        app(EmptyLegPaymentWebhookService::class)->applyIntent(
            $paymentIntent, $eventType, $this->currentWebhookEventId,
            $this->currentWebhookEventCreatedAt, 'webhook', $this->currentWebhookPayloadHash, $this->currentWebhookLivemode,
        );
    }

    private function handleRefundUpdated(object $refund, string $eventType): void
    {
        app(EmptyLegPaymentWebhookService::class)->applyRefund(
            $refund, $this->currentWebhookEventId, $eventType, 'webhook', $this->currentWebhookPayloadHash, $this->currentWebhookLivemode,
        );
    }

    private function handleInvoicePaid(object $invoice): void
    {
        $metadata = $this->extractMetadata($invoice);
        if ($this->flightMembershipService->isFlightMembershipContext($metadata, (string) ($invoice->subscription ?? ''), '')) {
            $this->handleFlightMembershipInvoicePaid($invoice, $metadata);

            return;
        }

        if ($this->isClientAccessSubscriptionBillingContext($metadata)) {
            $this->handleClientAccessSubscriptionInvoicePaid($invoice, $metadata);

            return;
        }

        if (($metadata['billing_context'] ?? null) === 'client_subscription') {
            $subscriptionId = (string) ($invoice->subscription ?? '');
            $subscriptionRecordId = (int) ($metadata['subscription_record_id'] ?? 0);
            $amount = ((int) ($invoice->amount_paid ?? $invoice->amount_due ?? 0)) / 100;
            $currency = strtoupper((string) ($invoice->currency ?? 'USD'));
            $periodStart = $this->extractInvoicePeriodDate($invoice, 'start');
            $periodEnd = $this->extractInvoicePeriodDate($invoice, 'end');

            $this->markClientSubscriptionPaid(
                subscriptionRecordId: $subscriptionRecordId,
                providerSubscriptionId: $subscriptionId,
                providerPaymentId: (string) ($invoice->payment_intent ?? $invoice->id ?? ''),
                amount: $amount,
                currency: $currency,
                gatewayPayload: json_decode(json_encode($invoice), true),
                periodStart: $periodStart,
                periodEnd: $periodEnd,
            );

            return;
        }

        $subscriptionId = (string) ($invoice->subscription ?? $metadata['provider_subscription_id'] ?? '');
        $paymentId = (int) ($metadata['aircraft_billing_payment_id'] ?? 0);
        $payment = $this->findAircraftBillingPayment(
            paymentId: $paymentId,
            providerSubscriptionId: $subscriptionId,
            checkoutSessionId: (string) ($metadata['provider_checkout_id'] ?? ''),
        );

        if (! $this->isAircraftBillingContext($metadata, $payment, $subscriptionId)) {
            return;
        }

        $aircraftId = (int) ($metadata['aircraft_id'] ?? 0);
        $providerId = (int) ($metadata['provider_id'] ?? 0);
        $planId = (int) ($metadata['billing_plan_id'] ?? 0);
        $amount = ((int) ($invoice->amount_paid ?? $invoice->amount_due ?? 0)) / 100;
        $currency = strtoupper((string) ($invoice->currency ?? 'USD'));
        $periodStart = $this->extractInvoicePeriodDate($invoice, 'start');
        $periodEnd = $this->extractInvoicePeriodDate($invoice, 'end');

        if ($payment && ($aircraftId === 0 || $providerId === 0 || $planId === 0)) {
            $aircraftId = $aircraftId ?: (int) $payment->aircraft_id;
            $providerId = $providerId ?: (int) $payment->provider_id;
            $planId = $planId ?: (int) $payment->billing_plan_id;
        }

        if (! $payment && $aircraftId > 0 && $providerId > 0 && $planId > 0) {
            $payment = AircraftBillingPayment::create([
                'provider_id' => $providerId,
                'aircraft_id' => $aircraftId,
                'billing_plan_id' => $planId,
                'amount' => $amount,
                'currency' => $currency,
                'billing_period_start' => $periodStart,
                'billing_period_end' => $periodEnd,
                'status' => 'pending',
                'provider' => 'stripe',
                'provider_subscription_id' => $subscriptionId ?: null,
            ]);
        }

        if (! $payment) {
            return;
        }

        $this->markAircraftBillingPaid(
            payment: $payment,
            providerPaymentId: (string) ($invoice->payment_intent ?? $invoice->id ?? ''),
            providerCustomerId: (string) ($invoice->customer ?? ''),
            providerInvoiceId: (string) ($invoice->id ?? ''),
            checkoutSessionId: (string) ($metadata['provider_checkout_id'] ?? $payment->provider_checkout_id ?? ''),
            subscriptionId: $subscriptionId,
            amount: $amount,
            currency: $currency,
            gatewayPayload: json_decode(json_encode($invoice), true),
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            userId: (int) ($metadata['user_id'] ?? 0),
        );
    }

    private function handleInvoicePaymentFailed(object $invoice): void
    {
        $metadata = $this->extractMetadata($invoice);
        if ($this->flightMembershipService->isFlightMembershipContext($metadata, (string) ($invoice->subscription ?? ''), '')) {
            $this->handleFlightMembershipInvoiceFailed($invoice, $metadata);

            return;
        }

        if ($this->isClientAccessSubscriptionBillingContext($metadata)) {
            $this->handleClientAccessSubscriptionInvoiceFailed($invoice, $metadata);

            return;
        }

        if (($metadata['billing_context'] ?? null) === 'client_subscription') {
            $subscriptionId = (string) ($invoice->subscription ?? '');
            Suscripcion::query()
                ->when($subscriptionId !== '', fn ($query) => $query->where('provider_subscription_id', $subscriptionId))
                ->when((int) ($metadata['subscription_record_id'] ?? 0) > 0, fn ($query) => $query->orWhere('id', (int) ($metadata['subscription_record_id'] ?? 0)))
                ->latest('id')
                ->first()?->update([
                    'status' => 'past_due',
                    'payment_status' => 'failed',
                ]);

            return;
        }

        $subscriptionId = (string) ($invoice->subscription ?? $metadata['provider_subscription_id'] ?? '');
        $payment = $this->findAircraftBillingPayment(
            paymentId: (int) ($metadata['aircraft_billing_payment_id'] ?? 0),
            providerSubscriptionId: $subscriptionId,
            checkoutSessionId: (string) ($metadata['provider_checkout_id'] ?? ''),
        );

        if (! $this->isAircraftBillingContext($metadata, $payment, $subscriptionId)) {
            return;
        }

        $aircraftId = (int) ($metadata['aircraft_id'] ?? $payment?->aircraft_id ?? 0);
        $this->markAircraftBillingFailed(
            payment: $payment,
            aircraftId: $aircraftId,
            subscriptionStatus: 'past_due',
            gatewayPayload: json_decode(json_encode($invoice), true),
            providerSubscriptionId: $subscriptionId,
            providerCustomerId: (string) ($invoice->customer ?? ''),
            providerInvoiceId: (string) ($invoice->id ?? ''),
        );
    }

    private function handleClientAccessCheckoutCompleted(object $session, array $metadata): void
    {
        $this->markAccessPaymentPaid(
            accessPaymentId: (int) ($metadata['access_payment_id'] ?? 0),
            providerPaymentId: (string) ($session->payment_intent ?? ''),
            gatewayPayload: json_decode(json_encode($session), true),
            checkoutSessionId: (string) ($session->id ?? ''),
        );
    }

    private function handleClientAccessSubscriptionCheckoutCompleted(object $session, array $metadata): void
    {
        $payment = AccessPayment::query()
            ->where('id', (int) ($metadata['access_payment_id'] ?? 0))
            ->orWhere('provider_checkout_id', (string) ($session->id ?? ''))
            ->latest('id')
            ->first();

        if (! $payment) {
            return;
        }

        $customerId = (string) ($session->customer ?? '');
        $subscriptionId = (string) ($session->subscription ?? '');
        $paymentStatus = (string) ($session->payment_status ?? '');
        $sessionStatus = (string) ($session->status ?? '');
        $isPaid = $paymentStatus === 'paid';

        if ($isPaid) {
            $periodStart = $payment->billing_period_start?->toDateString() ?: now()->toDateString();
            $periodEnd = $payment->billing_period_end?->toDateString() ?: now()->addMonthNoOverflow()->toDateString();

            $this->syncClientAccessSubscriptionPaidState(
                payment: $payment,
                providerSubscriptionId: $subscriptionId,
                providerCustomerId: $customerId,
                providerInvoiceId: (string) ($session->invoice ?? ''),
                providerPaymentId: (string) ($session->payment_intent ?? $session->id ?? ''),
                amount: ((int) ($session->amount_total ?? 0)) / 100,
                currency: strtoupper((string) ($session->currency ?? $payment->currency ?? 'USD')),
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                gatewayPayload: [
                    'source' => 'checkout_session_completed_paid',
                    'stripe_payload' => json_decode(json_encode($session), true),
                ],
            );

            return;
        }

        DB::transaction(function () use ($payment, $session, $customerId, $subscriptionId, $paymentStatus, $sessionStatus) {
            $payment->update([
                'provider_checkout_id' => (string) ($session->id ?? $payment->provider_checkout_id),
                'provider_customer_id' => $customerId !== '' ? $customerId : $payment->provider_customer_id,
                'provider_subscription_id' => $subscriptionId !== '' ? $subscriptionId : $payment->provider_subscription_id,
                'gateway_response' => [
                    'source' => 'checkout_session_completed_pending',
                    'checkout_status' => $sessionStatus,
                    'payment_status' => $paymentStatus,
                    'stripe_payload' => json_decode(json_encode($session), true),
                ],
            ]);

            DB::table('users')
                ->where('id', $payment->user_id)
                ->where(function ($query) use ($payment) {
                    $query->whereNull('access_payment_id')
                        ->orWhere('access_payment_id', '<=', $payment->id);
                })
                ->update([
                    'access_status' => 'payment_pending',
                    'provider_subscription_id' => $subscriptionId !== '' ? $subscriptionId : DB::raw('provider_subscription_id'),
                    'provider_customer_id' => $customerId !== '' ? $customerId : DB::raw('provider_customer_id'),
                    'access_payment_id' => $payment->id,
                    'updated_at' => now(),
                ]);
        });
    }

    private function handleClientAccessSubscriptionInvoicePaid(object $invoice, array $metadata): void
    {
        $providerSubscriptionId = (string) ($invoice->subscription ?? '');
        $providerCustomerId = (string) ($invoice->customer ?? '');
        $providerInvoiceId = (string) ($invoice->id ?? '');
        $userId = $this->resolveAccessSubscriptionUserId($metadata, $providerSubscriptionId, $providerCustomerId);
        if ($userId <= 0) {
            return;
        }

        $payment = DB::transaction(function () use ($invoice, $metadata, $userId, $providerInvoiceId, $providerSubscriptionId, $providerCustomerId) {
            Usuario::query()->whereKey($userId)->lockForUpdate()->first();

            $payment = $providerInvoiceId !== ''
                ? AccessPayment::query()
                    ->where('user_id', $userId)
                    ->where('provider_invoice_id', $providerInvoiceId)
                    ->lockForUpdate()
                    ->first()
                : null;

            if (! $payment && (int) ($metadata['access_payment_id'] ?? 0) > 0) {
                $candidate = AccessPayment::query()
                    ->where('user_id', $userId)
                    ->whereKey((int) $metadata['access_payment_id'])
                    ->lockForUpdate()
                    ->first();

                if ($candidate && in_array((string) $candidate->status, ['pending', 'processing', 'payment_pending'], true) && trim((string) $candidate->provider_invoice_id) === '') {
                    $payment = $candidate;
                }
            }

            if ($payment) {
                return $payment;
            }

            $latestSubscriptionPayment = $providerSubscriptionId !== ''
                ? AccessPayment::query()
                    ->where('user_id', $userId)
                    ->where('provider_subscription_id', $providerSubscriptionId)
                    ->latest('id')
                    ->first()
                : null;
            $planId = (int) ($metadata['billing_plan_id'] ?? $latestSubscriptionPayment?->billing_plan_id ?? 0);
            if ($planId <= 0) {
                Log::warning('client_access_invoice_paid_without_plan', [
                    'event_id' => $this->currentWebhookEventId,
                    'event_type' => $this->currentWebhookEventType,
                    'user_id' => $userId,
                    'provider_invoice_id' => $providerInvoiceId,
                    'provider_subscription_id' => $providerSubscriptionId,
                ]);

                return null;
            }

            return AccessPayment::create([
                'user_id' => $userId,
                'billing_plan_id' => $planId,
                'amount' => ((int) ($invoice->amount_paid ?? $invoice->amount_due ?? 0)) / 100,
                'currency' => strtoupper((string) ($invoice->currency ?? 'USD')),
                'billing_period_start' => $this->extractInvoicePeriodDate($invoice, 'start') ?: now()->toDateString(),
                'billing_period_end' => $this->extractInvoicePeriodDate($invoice, 'end') ?: now()->addMonthNoOverflow()->toDateString(),
                'status' => 'pending',
                'provider' => 'stripe',
                'provider_subscription_id' => $providerSubscriptionId ?: null,
                'provider_customer_id' => $providerCustomerId ?: null,
                'provider_invoice_id' => $providerInvoiceId ?: null,
            ]);
        });

        if (! $payment) {
            return;
        }

        $periodStart = $this->extractInvoicePeriodDate($invoice, 'start') ?: ($payment->billing_period_start?->toDateString() ?: now()->toDateString());
        $periodEnd = $this->extractInvoicePeriodDate($invoice, 'end') ?: ($payment->billing_period_end?->toDateString() ?: now()->addMonthNoOverflow()->toDateString());

        $this->syncClientAccessSubscriptionPaidState(
            payment: $payment,
            providerSubscriptionId: $providerSubscriptionId,
            providerCustomerId: $providerCustomerId,
            providerInvoiceId: $providerInvoiceId,
            providerPaymentId: (string) ($invoice->payment_intent ?? $invoice->id ?? ''),
            amount: ((int) ($invoice->amount_paid ?? $invoice->amount_due ?? 0)) / 100,
            currency: strtoupper((string) ($invoice->currency ?? $payment->currency ?? 'USD')),
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            gatewayPayload: json_decode(json_encode($invoice), true),
        );
    }

    private function handleClientAccessSubscriptionInvoiceFailed(object $invoice, array $metadata): void
    {
        $providerSubscriptionId = (string) ($invoice->subscription ?? '');
        $providerCustomerId = (string) ($invoice->customer ?? '');
        $providerInvoiceId = (string) ($invoice->id ?? '');
        $userId = $this->resolveAccessSubscriptionUserId($metadata, $providerSubscriptionId, $providerCustomerId);
        if ($userId <= 0) {
            return;
        }

        $payment = $this->findAccessPaymentForSubscription(
            userId: $userId,
            providerSubscriptionId: $providerSubscriptionId,
            providerInvoiceId: $providerInvoiceId,
            accessPaymentId: (int) ($metadata['access_payment_id'] ?? 0),
            billingPlanId: (int) ($metadata['billing_plan_id'] ?? 0),
            periodStart: $this->extractInvoicePeriodDate($invoice, 'start') ?: '',
            periodEnd: $this->extractInvoicePeriodDate($invoice, 'end') ?: '',
            planCode: (string) ($metadata['plan_code'] ?? ''),
        );
        if (! $payment) {
            return;
        }

        if ($this->accessPaymentStatusPrecedence((string) $payment->status) >= $this->accessPaymentStatusPrecedence('paid')) {
            Log::info('client_access_invoice_failed_ignored_terminal_payment', [
                'event_id' => $this->currentWebhookEventId,
                'event_type' => $this->currentWebhookEventType,
                'user_id' => $userId,
                'access_payment_id' => $payment->id,
                'billing_plan_id' => $payment->billing_plan_id,
                'provider_invoice_id' => $providerInvoiceId,
                'provider_subscription_id' => $providerSubscriptionId,
                'old_status' => $payment->status,
                'new_status' => $payment->status,
            ]);

            return;
        }

        $retryAt = ! empty($invoice->next_payment_attempt)
            ? Carbon::createFromTimestamp((int) $invoice->next_payment_attempt)
            : null;
        $graceEndsAt = now()->addDays(7);
        $reason = (string) (
            Arr::get(json_decode(json_encode($invoice), true), 'last_finalization_error.message')
            ?? Arr::get(json_decode(json_encode($invoice), true), 'last_payment_error.message')
            ?? 'Stripe informo un pago fallido para la renovacion del acceso comercial.'
        );

        DB::transaction(function () use ($payment, $invoice, $providerSubscriptionId, $providerCustomerId, $providerInvoiceId, $retryAt, $graceEndsAt, $reason) {
            $gatewayResponse = is_array($payment->gateway_response) ? $payment->gateway_response : [];
            $gatewayResponse['invoice'] = json_decode(json_encode($invoice), true);
            $gatewayResponse['subscription'] = array_merge(
                is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [],
                [
                    'status' => 'past_due',
                    'provider_subscription_id' => $providerSubscriptionId,
                    'provider_customer_id' => $providerCustomerId,
                    'source' => 'invoice_payment_failed',
                    'synced_at' => now()->toIso8601String(),
                ],
            );

            $payment->update([
                'status' => 'past_due',
                'provider_subscription_id' => $providerSubscriptionId ?: $payment->provider_subscription_id,
                'provider_customer_id' => $providerCustomerId ?: $payment->provider_customer_id,
                'provider_invoice_id' => $providerInvoiceId ?: $payment->provider_invoice_id,
                'provider_payment_id' => (string) ($invoice->payment_intent ?? $payment->provider_payment_id),
                'failure_reason' => $reason,
                'retry_count' => (int) $payment->retry_count + 1,
                'grace_period_ends_at' => $graceEndsAt,
                'gateway_response' => $gatewayResponse,
            ]);

            DB::table('users')
                ->where('id', $payment->user_id)
                ->where(function ($query) use ($payment) {
                    $query->whereNull('access_payment_id')
                        ->orWhere('access_payment_id', '<=', $payment->id);
                })
                ->update([
                    'access_status' => 'past_due',
                    'has_paid_access' => true,
                    'grace_period_ends_at' => $graceEndsAt,
                    'next_retry_at' => $retryAt,
                    'provider_subscription_id' => $providerSubscriptionId ?: DB::raw('provider_subscription_id'),
                    'provider_customer_id' => $providerCustomerId ?: DB::raw('provider_customer_id'),
                    'access_payment_id' => $payment->id,
                    'updated_at' => now(),
                ]);
        });

        $this->createAccessNotification(
            userId: $payment->user_id,
            type: 'access_payment_failed',
            title: 'Pago de suscripcion comercial fallido',
            message: 'No pudimos renovar automaticamente tu suscripcion comercial. Tu cuenta entro en periodo de gracia mientras actualizas tu metodo de pago.',
            data: [
                'provider_subscription_id' => $providerSubscriptionId,
                'provider_customer_id' => $providerCustomerId,
                'provider_invoice_id' => $providerInvoiceId,
                'next_retry_at' => $retryAt?->toIso8601String(),
                'grace_period_ends_at' => $graceEndsAt->toIso8601String(),
                'failure_reason' => $reason,
            ],
        );
    }

    private function handleFlightMembershipCheckoutCompleted(object $session, array $metadata): void
    {
        $this->flightMembershipService->syncCheckoutCompleted($session, $metadata);
    }

    private function handleFlightMembershipInvoicePaid(object $invoice, array $metadata): void
    {
        $this->flightMembershipService->handleInvoicePaid($invoice, $metadata);
    }

    private function handleFlightMembershipInvoiceFailed(object $invoice, array $metadata): void
    {
        $this->flightMembershipService->handleInvoicePaymentFailed($invoice, $metadata);
    }

    private function handleAircraftBillingCheckoutCompleted(object $session, array $metadata): void
    {
        $payment = $this->findAircraftBillingPayment(
            paymentId: (int) ($metadata['aircraft_billing_payment_id'] ?? 0),
            providerSubscriptionId: (string) ($session->subscription ?? ''),
            checkoutSessionId: (string) ($session->id ?? ''),
        );

        if (! $payment) {
            return;
        }

        $gatewayPayload = json_decode(json_encode($session), true);
        $subscriptionStatus = strtolower((string) ($session->subscription->status ?? ''));
        $isConfirmedPayment = $this->isStripePaymentConfirmed($gatewayPayload);

        $this->syncAircraftBillingCheckoutState(
            payment: $payment,
            gatewayPayload: $gatewayPayload,
            providerCheckoutId: (string) ($session->id ?? ''),
            providerSubscriptionId: (string) ($session->subscription ?? ''),
            providerCustomerId: (string) ($session->customer ?? ''),
            providerInvoiceId: (string) ($session->invoice ?? data_get($gatewayPayload, 'subscription.latest_invoice.id', '')),
            providerPaymentId: (string) ($session->payment_intent ?? data_get($gatewayPayload, 'subscription.latest_invoice.payment_intent.id', '')),
            subscriptionStatus: $subscriptionStatus !== '' ? $subscriptionStatus : 'pending',
            userId: (int) ($metadata['user_id'] ?? 0),
        );

        if (! $isConfirmedPayment) {
            return;
        }

        $this->markAircraftBillingPaid(
            payment: $payment,
            providerPaymentId: (string) ($session->payment_intent ?? data_get($gatewayPayload, 'subscription.latest_invoice.payment_intent.id', '')),
            providerCustomerId: (string) ($session->customer ?? ''),
            providerInvoiceId: (string) ($session->invoice ?? data_get($gatewayPayload, 'subscription.latest_invoice.id', '')),
            checkoutSessionId: (string) ($session->id ?? ''),
            subscriptionId: (string) ($session->subscription ?? ''),
            amount: ((int) ($session->amount_total ?? 0)) / 100,
            currency: strtoupper((string) ($session->currency ?? $payment->currency ?? 'USD')),
            gatewayPayload: $gatewayPayload,
            periodStart: $payment->billing_period_start?->toDateString() ?: now()->startOfMonth()->toDateString(),
            periodEnd: $payment->billing_period_end?->toDateString() ?: now()->endOfMonth()->toDateString(),
            userId: (int) ($metadata['user_id'] ?? 0),
        );
    }

    private function handleClientSubscriptionCheckoutCompleted(object $session, array $metadata): void
    {
        $subscriptionRecordId = (int) ($metadata['subscription_record_id'] ?? 0);
        $providerSubscriptionId = (string) ($session->subscription ?? '');

        $subscription = $subscriptionRecordId > 0 ? Suscripcion::find($subscriptionRecordId) : null;
        if (! $subscription && $providerSubscriptionId !== '') {
            $subscription = Suscripcion::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->latest('id')
                ->first();
        }

        if (! $subscription) {
            return;
        }

        $startsAt = now()->startOfDay();
        $endsAt = $subscription->plan?->billing_cycle === 'yearly'
            ? now()->addYear()->endOfDay()
            : now()->addMonth()->endOfDay();

        $subscription->update([
            'status' => 'active',
            'payment_status' => 'paid',
            'payment_provider' => 'stripe',
            'provider_subscription_id' => $providerSubscriptionId !== '' ? $providerSubscriptionId : $subscription->provider_subscription_id,
            'started_at' => $subscription->started_at ?: $startsAt,
            'starts_at' => $subscription->starts_at ?: $startsAt,
            'expires_at' => $subscription->expires_at ?: $endsAt,
            'ends_at' => $subscription->ends_at ?: $endsAt,
            'renews_at' => $subscription->renews_at ?: $endsAt,
            'cancelled_at' => null,
        ]);
    }

    private function handleCustomerSubscriptionUpdated(object $subscriptionPayload): void
    {
        $metadata = $this->extractMetadata($subscriptionPayload);
        $providerSubscriptionId = (string) ($subscriptionPayload->id ?? '');
        $providerCustomerId = (string) ($subscriptionPayload->customer ?? '');

        if ($this->flightMembershipService->isFlightMembershipContext($metadata, $providerSubscriptionId, '')) {
            $this->flightMembershipService->handleSubscriptionUpdated($subscriptionPayload, $metadata);

            return;
        }

        $aircraftPayment = $this->findAircraftBillingPayment(
            paymentId: (int) ($metadata['aircraft_billing_payment_id'] ?? 0),
            providerSubscriptionId: $providerSubscriptionId,
            checkoutSessionId: (string) ($metadata['provider_checkout_id'] ?? ''),
        );

        if ($this->isAircraftBillingContext($metadata, $aircraftPayment, $providerSubscriptionId)) {
            $this->handleAircraftBillingSubscriptionUpdated($subscriptionPayload, $metadata, $aircraftPayment);

            return;
        }

        if ($this->isClientAccessSubscriptionBillingContext($metadata, (string) ($subscriptionPayload->id ?? ''), (string) ($subscriptionPayload->customer ?? ''))) {
            $userId = $this->resolveAccessSubscriptionUserId($metadata, $providerSubscriptionId, $providerCustomerId);
            if ($userId <= 0) {
                return;
            }

            $status = (string) ($subscriptionPayload->status ?? 'active');
            $periodEnd = ! empty($subscriptionPayload->current_period_end)
                ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_end)->endOfDay()
                : null;
            $cancelledAt = ! empty($subscriptionPayload->canceled_at)
                ? Carbon::createFromTimestamp((int) $subscriptionPayload->canceled_at)
                : null;

            $payment = $this->findAccessPaymentForSubscription(
                userId: $userId,
                providerSubscriptionId: $providerSubscriptionId,
                accessPaymentId: (int) ($metadata['access_payment_id'] ?? 0),
                billingPlanId: (int) ($metadata['billing_plan_id'] ?? 0),
                planCode: (string) ($metadata['plan_code'] ?? ''),
            );

            $this->syncClientAccessSubscriptionSnapshot(
                userId: $userId,
                providerSubscriptionId: $providerSubscriptionId,
                providerCustomerId: $providerCustomerId,
                subscriptionPayload: $subscriptionPayload,
                payment: $payment,
                source: 'customer_subscription_updated',
            );

            if (in_array($status, ['unpaid', 'paused', 'incomplete_expired', 'canceled'], true)) {

                $this->createAccessNotification(
                    userId: $userId,
                    type: 'access_subscription_status_changed',
                    title: 'Actualizacion de suscripcion comercial',
                    message: $status === 'canceled'
                        ? 'Stripe notifico que la suscripcion comercial fue cancelada.'
                        : 'Stripe notifico que la suscripcion comercial quedo suspendida por falta de pago.',
                    data: [
                        'provider_subscription_id' => $providerSubscriptionId,
                        'provider_customer_id' => $providerCustomerId,
                        'stripe_status' => $status,
                        'cancelled_at' => $cancelledAt?->toIso8601String(),
                    ],
                );
            }

            return;
        }

        if (($metadata['billing_context'] ?? null) !== 'client_subscription') {
            return;
        }

        $providerSubscriptionId = (string) ($subscriptionPayload->id ?? '');
        $subscriptionRecordId = (int) ($metadata['subscription_record_id'] ?? 0);
        $subscription = $subscriptionRecordId > 0 ? Suscripcion::find($subscriptionRecordId) : null;

        if (! $subscription && $providerSubscriptionId !== '') {
            $subscription = Suscripcion::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->latest('id')
                ->first();
        }

        if (! $subscription) {
            return;
        }

        $status = (string) ($subscriptionPayload->status ?? 'active');
        $currentPeriodStart = ! empty($subscriptionPayload->current_period_start)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_start)->startOfDay()
            : $subscription->starts_at;
        $currentPeriodEnd = ! empty($subscriptionPayload->current_period_end)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_end)->endOfDay()
            : $subscription->ends_at;
        $cancelAt = ! empty($subscriptionPayload->cancel_at)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->cancel_at)->endOfDay()
            : null;

        $subscription->update([
            'status' => $status === 'canceled' ? 'cancelled' : ($status === 'active' ? 'active' : $status),
            'payment_status' => in_array($status, ['active', 'trialing'], true) ? 'paid' : ($status === 'past_due' ? 'failed' : $subscription->payment_status),
            'payment_provider' => 'stripe',
            'provider_subscription_id' => $providerSubscriptionId ?: $subscription->provider_subscription_id,
            'started_at' => $subscription->started_at ?: $currentPeriodStart,
            'starts_at' => $currentPeriodStart ?: $subscription->starts_at,
            'expires_at' => $currentPeriodEnd ?: $subscription->expires_at,
            'ends_at' => $currentPeriodEnd ?: $subscription->ends_at,
            'renews_at' => ($subscriptionPayload->cancel_at_period_end ?? false) ? $cancelAt : ($currentPeriodEnd ?: $subscription->renews_at),
            'cancelled_at' => $status === 'canceled'
                ? (! empty($subscriptionPayload->canceled_at)
                    ? Carbon::createFromTimestamp((int) $subscriptionPayload->canceled_at)
                    : now())
                : null,
        ]);
    }

    private function handleCustomerSubscriptionDeleted(object $subscriptionPayload): void
    {
        $metadata = $this->extractMetadata($subscriptionPayload);
        $providerSubscriptionId = (string) ($subscriptionPayload->id ?? '');
        $providerCustomerId = (string) ($subscriptionPayload->customer ?? '');

        if ($this->flightMembershipService->isFlightMembershipContext($metadata, $providerSubscriptionId, '')) {
            $this->flightMembershipService->handleSubscriptionDeleted($subscriptionPayload, $metadata);

            return;
        }

        $aircraftPayment = $this->findAircraftBillingPayment(
            paymentId: (int) ($metadata['aircraft_billing_payment_id'] ?? 0),
            providerSubscriptionId: $providerSubscriptionId,
            checkoutSessionId: (string) ($metadata['provider_checkout_id'] ?? ''),
        );

        if ($this->isAircraftBillingContext($metadata, $aircraftPayment, $providerSubscriptionId)) {
            $this->handleAircraftBillingSubscriptionDeleted($subscriptionPayload, $metadata, $aircraftPayment);

            return;
        }

        if ($this->isClientAccessSubscriptionBillingContext($metadata, (string) ($subscriptionPayload->id ?? ''), (string) ($subscriptionPayload->customer ?? ''))) {
            $userId = $this->resolveAccessSubscriptionUserId($metadata, $providerSubscriptionId, $providerCustomerId);
            if ($userId <= 0) {
                return;
            }

            $periodEnd = ! empty($subscriptionPayload->current_period_end)
                ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_end)->endOfDay()
                : (! empty($subscriptionPayload->ended_at)
                    ? Carbon::createFromTimestamp((int) $subscriptionPayload->ended_at)->endOfDay()
                    : now());
            $periodStillActive = $periodEnd->isFuture();

            $payment = $this->findAccessPaymentForSubscription(
                userId: $userId,
                providerSubscriptionId: $providerSubscriptionId,
                accessPaymentId: (int) ($metadata['access_payment_id'] ?? 0),
                billingPlanId: (int) ($metadata['billing_plan_id'] ?? 0),
                planCode: (string) ($metadata['plan_code'] ?? ''),
            );
            $this->syncClientAccessSubscriptionSnapshot(
                userId: $userId,
                providerSubscriptionId: $providerSubscriptionId,
                providerCustomerId: $providerCustomerId,
                subscriptionPayload: $subscriptionPayload,
                payment: $payment,
                source: 'customer_subscription_deleted',
            );

            if ($payment) {
                $gatewayResponse = is_array($payment->gateway_response) ? $payment->gateway_response : [];
                $subscriptionSnapshot = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];
                $pendingChange = is_array($subscriptionSnapshot['pending_plan_change'] ?? null)
                    ? $subscriptionSnapshot['pending_plan_change']
                    : null;

                if (($subscriptionSnapshot['termination_reason'] ?? null) === 'plan_change' && $pendingChange) {
                    $pendingChange['status'] = 'ready_for_checkout';
                    $pendingChange['ready_at'] = now()->toIso8601String();
                    $subscriptionSnapshot['pending_plan_change'] = $pendingChange;
                    $gatewayResponse['subscription'] = $subscriptionSnapshot;

                    Log::info('client_access_plan_change_ready', [
                        'user_id' => $userId,
                        'current_plan_id' => $payment->billing_plan_id,
                        'target_plan_id' => (int) ($pendingChange['billing_plan_id'] ?? 0),
                        'provider_subscription_id' => $providerSubscriptionId,
                        'effective_at' => $pendingChange['effective_at'] ?? null,
                        'status' => 'ready_for_checkout',
                    ]);
                }

                $payment->update([
                    'status' => 'cancelled',
                    'billing_period_end' => $periodEnd->toDateString(),
                    'gateway_response' => $gatewayResponse ?: $payment->gateway_response,
                ]);
            }

            DB::table('users')->where('id', $userId)->update([
                'access_status' => $periodStillActive ? 'active' : 'expired',
                'has_paid_access' => $periodStillActive,
                'grace_period_ends_at' => null,
                'next_retry_at' => null,
                'provider_subscription_id' => $providerSubscriptionId ?: DB::raw('provider_subscription_id'),
                'provider_customer_id' => $providerCustomerId ?: DB::raw('provider_customer_id'),
                'access_expires_at' => $periodEnd,
                'updated_at' => now(),
            ]);

            $this->createAccessNotification(
                userId: $userId,
                type: 'access_subscription_cancelled',
                title: 'Suscripcion comercial cancelada',
                message: 'Stripe confirmo la cancelacion de la suscripcion comercial.',
                data: [
                    'provider_subscription_id' => $providerSubscriptionId,
                    'provider_customer_id' => $providerCustomerId,
                    'ended_at' => $periodEnd->toIso8601String(),
                ],
            );

            return;
        }

        if (($metadata['billing_context'] ?? null) !== 'client_subscription') {
            return;
        }

        $providerSubscriptionId = (string) ($subscriptionPayload->id ?? '');
        $subscriptionRecordId = (int) ($metadata['subscription_record_id'] ?? 0);
        $subscription = $subscriptionRecordId > 0 ? Suscripcion::find($subscriptionRecordId) : null;

        if (! $subscription && $providerSubscriptionId !== '') {
            $subscription = Suscripcion::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->latest('id')
                ->first();
        }

        if (! $subscription) {
            return;
        }

        $endedAt = ! empty($subscriptionPayload->ended_at)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->ended_at)->endOfDay()
            : now();

        $subscription->update([
            'status' => 'cancelled',
            'payment_status' => 'cancelled',
            'ends_at' => $endedAt,
            'expires_at' => $endedAt,
            'renews_at' => null,
            'cancelled_at' => ! empty($subscriptionPayload->canceled_at)
                ? Carbon::createFromTimestamp((int) $subscriptionPayload->canceled_at)
                : now(),
        ]);

        Pago::create([
            'user_id' => $subscription->user_id,
            'subscription_id' => $subscription->id,
            'payment_type' => 'subscription',
            'amount' => 0,
            'currency' => 'USD',
            'provider' => 'stripe',
            'transaction_reference' => $providerSubscriptionId ?: $subscription->provider_subscription_id,
            'status' => 'cancelled',
            'failure_reason' => 'Stripe notifico la cancelacion de la suscripcion.',
            'gateway_response' => [
                'source' => 'customer_subscription_deleted',
                'stripe_payload' => json_decode(json_encode($subscriptionPayload), true),
            ],
        ]);
    }

    private function markAccessPaymentPaid(int $accessPaymentId, string $providerPaymentId, array $gatewayPayload, string $checkoutSessionId = ''): void
    {
        if ($accessPaymentId <= 0) {
            return;
        }

        $payment = AccessPayment::find($accessPaymentId);
        if (! $payment) {
            return;
        }

        DB::transaction(function () use ($payment, $providerPaymentId, $gatewayPayload, $checkoutSessionId) {
            $periodStart = $payment->billing_period_start ?: now()->toDateString();
            $periodEnd = $payment->billing_period_end ?: now()->addMonthNoOverflow()->toDateString();
            $cardBrand = (string) (
                data_get($gatewayPayload, 'payment_method_details.card.brand')
                ?? data_get($gatewayPayload, 'charges.data.0.payment_method_details.card.brand')
                ?? ''
            );
            $cardLast4 = (string) (
                data_get($gatewayPayload, 'payment_method_details.card.last4')
                ?? data_get($gatewayPayload, 'charges.data.0.payment_method_details.card.last4')
                ?? ''
            );

            $payment->update([
                'status' => 'paid',
                'provider_payment_id' => $providerPaymentId ?: $payment->provider_payment_id,
                'provider_checkout_id' => $checkoutSessionId ?: $payment->provider_checkout_id,
                'billing_period_start' => $periodStart,
                'billing_period_end' => $periodEnd,
                'card_brand' => $cardBrand !== '' ? $cardBrand : $payment->card_brand,
                'card_last4' => $cardLast4 !== '' ? $cardLast4 : $payment->card_last4,
                'paid_at' => now(),
                'gateway_response' => $gatewayPayload,
            ]);

            DB::table('users')
                ->where('id', $payment->user_id)
                ->where(function ($query) use ($payment) {
                    $query->whereNull('access_payment_id')
                        ->orWhere('access_payment_id', '<=', $payment->id);
                })
                ->update([
                    'access_status' => 'active',
                    'has_paid_access' => true,
                    'paid_access_at' => now(),
                    'access_expires_at' => Carbon::parse($periodEnd)->endOfDay(),
                    'access_payment_id' => $payment->id,
                    'updated_at' => now(),
                ]);
        });
    }

    private function markClientSubscriptionPaid(
        int $subscriptionRecordId,
        string $providerSubscriptionId,
        string $providerPaymentId,
        float $amount,
        string $currency,
        array $gatewayPayload,
        ?string $periodStart,
        ?string $periodEnd,
    ): void {
        $subscription = $subscriptionRecordId > 0 ? Suscripcion::find($subscriptionRecordId) : null;
        if (! $subscription && $providerSubscriptionId !== '') {
            $subscription = Suscripcion::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->latest('id')
                ->first();
        }

        if (! $subscription) {
            return;
        }

        DB::transaction(function () use ($subscription, $providerSubscriptionId, $providerPaymentId, $amount, $currency, $gatewayPayload, $periodStart, $periodEnd) {
            $startsAt = $periodStart ? Carbon::parse($periodStart)->startOfDay() : now()->startOfDay();
            $endsAt = $periodEnd
                ? Carbon::parse($periodEnd)->endOfDay()
                : (($subscription->plan?->billing_cycle === 'yearly') ? now()->addYear()->endOfDay() : now()->addMonth()->endOfDay());

            $subscription->update([
                'status' => 'active',
                'payment_status' => 'paid',
                'payment_provider' => 'stripe',
                'provider_subscription_id' => $providerSubscriptionId ?: $subscription->provider_subscription_id,
                'started_at' => $subscription->started_at ?: $startsAt,
                'starts_at' => $startsAt,
                'expires_at' => $endsAt,
                'ends_at' => $endsAt,
                'renews_at' => $endsAt,
                'cancelled_at' => null,
            ]);

            $pendingPayment = Pago::query()
                ->where('subscription_id', $subscription->id)
                ->where('provider', 'stripe')
                ->where('payment_type', 'subscription')
                ->where('status', 'pending')
                ->latest('id')
                ->first();

            if ($pendingPayment) {
                $pendingPayment->update([
                    'amount' => $amount > 0 ? $amount : $pendingPayment->amount,
                    'currency' => $currency ?: $pendingPayment->currency,
                    'transaction_reference' => $providerSubscriptionId ?: $providerPaymentId ?: $pendingPayment->transaction_reference,
                    'stripe_payment_intent_id' => $providerPaymentId ?: $pendingPayment->stripe_payment_intent_id,
                    'status' => 'paid',
                    'paid_at' => now(),
                    'failure_reason' => null,
                    'gateway_response' => $gatewayPayload,
                ]);
            } else {
                Pago::create([
                    'user_id' => $subscription->user_id,
                    'subscription_id' => $subscription->id,
                    'payment_type' => 'subscription',
                    'amount' => $amount > 0 ? $amount : (float) ($subscription->plan?->amount ?: $subscription->plan?->price_monthly ?: $subscription->plan?->price ?: 0),
                    'currency' => $currency ?: strtoupper((string) ($subscription->plan?->currency ?: 'USD')),
                    'provider' => 'stripe',
                    'transaction_reference' => $providerSubscriptionId ?: $providerPaymentId,
                    'stripe_payment_intent_id' => $providerPaymentId ?: null,
                    'status' => 'paid',
                    'paid_at' => now(),
                    'gateway_response' => $gatewayPayload,
                ]);
            }
        });
    }

    private function markAccessPaymentFailed(int $accessPaymentId, string $reason): void
    {
        if ($accessPaymentId <= 0) {
            return;
        }

        $payment = AccessPayment::find($accessPaymentId);
        if (! $payment) {
            return;
        }

        $payment->update([
            'status' => 'failed',
            'gateway_response' => ['reason' => $reason],
        ]);

        DB::table('users')->where('id', $payment->user_id)->update([
            'access_status' => 'payment_failed',
            'updated_at' => now(),
        ]);
    }

    private function markAircraftBillingPaid(
        AircraftBillingPayment $payment,
        string $providerPaymentId,
        string $providerCustomerId,
        string $providerInvoiceId,
        string $checkoutSessionId,
        string $subscriptionId,
        float $amount,
        string $currency,
        array $gatewayPayload,
        ?string $periodStart,
        ?string $periodEnd,
        int $userId,
    ): void {
        $this->providerAircraftSubscriptionService->syncPaidSubscription(
            payment: $payment,
            providerPaymentId: $providerPaymentId,
            providerCustomerId: $providerCustomerId,
            providerInvoiceId: $providerInvoiceId,
            checkoutSessionId: $checkoutSessionId,
            subscriptionId: $subscriptionId,
            amount: $amount,
            currency: $currency,
            gatewayPayload: $gatewayPayload,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            userId: $userId,
        );
    }

    private function syncAircraftBillingCheckoutState(
        AircraftBillingPayment $payment,
        array $gatewayPayload,
        string $providerCheckoutId,
        string $providerSubscriptionId,
        string $providerCustomerId,
        string $providerInvoiceId,
        string $providerPaymentId,
        string $subscriptionStatus,
        int $userId,
    ): void {
        $this->providerAircraftSubscriptionService->syncCheckoutState(
            payment: $payment,
            gatewayPayload: $gatewayPayload,
            providerCheckoutId: $providerCheckoutId,
            providerSubscriptionId: $providerSubscriptionId,
            providerCustomerId: $providerCustomerId,
            providerInvoiceId: $providerInvoiceId,
            providerPaymentId: $providerPaymentId,
            subscriptionStatus: $subscriptionStatus,
            userId: $userId,
        );
    }

    private function markAircraftBillingFailed(
        ?AircraftBillingPayment $payment,
        int $aircraftId,
        string $subscriptionStatus,
        array $gatewayPayload,
        string $providerSubscriptionId = '',
        string $providerCustomerId = '',
        string $providerInvoiceId = '',
    ): void {
        if (! $payment && $aircraftId <= 0) {
            return;
        }

        $this->providerAircraftSubscriptionService->syncFailedSubscription(
            payment: $payment,
            aircraftId: $aircraftId,
            subscriptionStatus: $subscriptionStatus,
            gatewayPayload: $gatewayPayload,
            providerSubscriptionId: $providerSubscriptionId,
            providerCustomerId: $providerCustomerId,
            providerInvoiceId: $providerInvoiceId,
        );
    }

    private function handleAircraftBillingSubscriptionUpdated(
        object $subscriptionPayload,
        array $metadata,
        ?AircraftBillingPayment $payment,
    ): void {
        $subscriptionId = (string) ($subscriptionPayload->id ?? '');
        $status = trim(strtolower((string) ($subscriptionPayload->status ?? 'pending'))) ?: 'pending';
        $customerId = (string) ($subscriptionPayload->customer ?? '');
        $periodStart = ! empty($subscriptionPayload->current_period_start)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_start)->toDateString()
            : null;
        $periodEnd = ! empty($subscriptionPayload->current_period_end)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_end)->toDateString()
            : null;

        if (! $payment && $subscriptionId !== '') {
            $payment = $this->findAircraftBillingPayment(providerSubscriptionId: $subscriptionId);
        }

        if (! $payment) {
            return;
        }

        $this->providerAircraftSubscriptionService->syncSubscriptionUpdate(
            payment: $payment,
            stripeStatus: $status,
            customerId: $customerId,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            cancelAtPeriodEnd: (bool) ($subscriptionPayload->cancel_at_period_end ?? false),
            cancelledAt: ! empty($subscriptionPayload->canceled_at)
                ? Carbon::createFromTimestamp((int) $subscriptionPayload->canceled_at)
                : null,
            payload: json_decode(json_encode($subscriptionPayload), true),
            userId: (int) ($metadata['user_id'] ?? 0),
        );
    }

    private function handleAircraftBillingSubscriptionDeleted(
        object $subscriptionPayload,
        array $metadata,
        ?AircraftBillingPayment $payment,
    ): void {
        $subscriptionId = (string) ($subscriptionPayload->id ?? '');
        $customerId = (string) ($subscriptionPayload->customer ?? '');

        if (! $payment && $subscriptionId !== '') {
            $payment = $this->findAircraftBillingPayment(providerSubscriptionId: $subscriptionId);
        }

        $this->markAircraftBillingFailed(
            payment: $payment,
            aircraftId: (int) ($metadata['aircraft_id'] ?? $payment?->aircraft_id ?? 0),
            subscriptionStatus: 'cancelled',
            gatewayPayload: json_decode(json_encode($subscriptionPayload), true),
            providerSubscriptionId: $subscriptionId,
            providerCustomerId: $customerId,
        );
    }

    private function findAircraftBillingPayment(
        int $paymentId = 0,
        string $providerSubscriptionId = '',
        string $checkoutSessionId = '',
    ): ?AircraftBillingPayment {
        if ($paymentId > 0) {
            $payment = AircraftBillingPayment::find($paymentId);
            if ($payment) {
                return $payment;
            }
        }

        if ($providerSubscriptionId !== '') {
            $payment = AircraftBillingPayment::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->latest('id')
                ->first();

            if ($payment) {
                return $payment;
            }

            $subscription = SuscripcionAeronave::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->latest('id')
                ->first();

            if ($subscription) {
                return AircraftBillingPayment::query()
                    ->where('aircraft_id', $subscription->aircraft_id)
                    ->where('billing_plan_id', $subscription->plan_id)
                    ->latest('id')
                    ->first();
            }
        }

        if ($checkoutSessionId !== '') {
            return AircraftBillingPayment::query()
                ->where('provider_checkout_id', $checkoutSessionId)
                ->latest('id')
                ->first();
        }

        return null;
    }

    private function isAircraftBillingContext(
        array $metadata,
        ?AircraftBillingPayment $payment = null,
        string $providerSubscriptionId = '',
    ): bool {
        if (($metadata['billing_context'] ?? null) === 'provider_aircraft_subscription') {
            return true;
        }

        if (($metadata['billing_type'] ?? null) === 'monthly_aircraft_subscription') {
            return true;
        }

        if (($metadata['action'] ?? null) === 'activate_aircraft') {
            return true;
        }

        if ($payment) {
            return true;
        }

        if ($providerSubscriptionId === '') {
            return false;
        }

        return SuscripcionAeronave::query()
            ->where('provider_subscription_id', $providerSubscriptionId)
            ->exists()
            || AircraftBillingPayment::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->exists();
    }

    private function isStripePaymentConfirmed(array $gatewayPayload): bool
    {
        $paymentStatus = strtolower((string) data_get($gatewayPayload, 'payment_status', ''));
        $paymentIntentStatus = strtolower((string) (
            data_get($gatewayPayload, 'payment_intent.status')
            ?? data_get($gatewayPayload, 'subscription.latest_invoice.payment_intent.status')
            ?? ''
        ));
        $invoiceStatus = strtolower((string) (
            data_get($gatewayPayload, 'invoice.status')
            ?? data_get($gatewayPayload, 'subscription.latest_invoice.status')
            ?? ''
        ));

        return in_array($paymentStatus, ['paid', 'no_payment_required'], true)
            || $paymentIntentStatus === 'succeeded'
            || $invoiceStatus === 'paid';
    }

    private function isClientAccessSubscriptionBillingContext(array $metadata, string $providerSubscriptionId = '', string $providerCustomerId = ''): bool
    {
        if (($metadata['billing_context'] ?? null) === 'client_access_subscription') {
            return true;
        }

        if ($providerSubscriptionId === '' && $providerCustomerId === '') {
            return false;
        }

        return Usuario::query()
            ->when($providerSubscriptionId !== '', fn ($query) => $query->where('provider_subscription_id', $providerSubscriptionId))
            ->when($providerCustomerId !== '', fn ($query) => $query->orWhere('provider_customer_id', $providerCustomerId))
            ->exists();
    }

    private function findAccessPaymentForSubscription(
        int $userId,
        string $providerSubscriptionId = '',
        string $providerInvoiceId = '',
        string $providerCheckoutId = '',
        int $accessPaymentId = 0,
        int $billingPlanId = 0,
        string $periodStart = '',
        string $periodEnd = '',
        string $planCode = '',
    ): ?AccessPayment {
        $exactMatch = $this->uniqueAccessPaymentCandidate(
            AccessPayment::query()->where('user_id', $userId)->where('provider_invoice_id', $providerInvoiceId),
            'provider_invoice_id',
            compact('userId', 'providerInvoiceId', 'providerSubscriptionId', 'accessPaymentId', 'billingPlanId', 'planCode'),
            $providerInvoiceId !== '',
        );
        if ($exactMatch) {
            return $exactMatch;
        }

        $exactMatch = $this->uniqueAccessPaymentCandidate(
            AccessPayment::query()->where('user_id', $userId)->where('provider_subscription_id', $providerSubscriptionId),
            'provider_subscription_id',
            compact('userId', 'providerInvoiceId', 'providerSubscriptionId', 'accessPaymentId', 'billingPlanId', 'planCode'),
            $providerSubscriptionId !== '',
        );
        if ($exactMatch) {
            return $exactMatch;
        }

        $exactMatch = $this->uniqueAccessPaymentCandidate(
            AccessPayment::query()->where('user_id', $userId)->where('provider_checkout_id', $providerCheckoutId),
            'provider_checkout_id',
            compact('userId', 'providerInvoiceId', 'providerSubscriptionId', 'providerCheckoutId', 'accessPaymentId', 'billingPlanId', 'planCode'),
            $providerCheckoutId !== '',
        );
        if ($exactMatch) {
            return $exactMatch;
        }

        $exactMatch = $this->uniqueAccessPaymentCandidate(
            AccessPayment::query()->where('user_id', $userId)->whereKey($accessPaymentId),
            'access_payment_id',
            compact('userId', 'providerInvoiceId', 'providerSubscriptionId', 'accessPaymentId', 'billingPlanId', 'planCode'),
            $accessPaymentId > 0,
        );
        if ($exactMatch) {
            return $exactMatch;
        }

        $exactMatch = $this->uniqueAccessPaymentCandidate(
            AccessPayment::query()
                ->where('user_id', $userId)
                ->where('billing_plan_id', $billingPlanId)
                ->whereDate('billing_period_start', $periodStart)
                ->whereDate('billing_period_end', $periodEnd),
            'billing_plan_period',
            compact('userId', 'providerInvoiceId', 'providerSubscriptionId', 'accessPaymentId', 'billingPlanId', 'periodStart', 'periodEnd', 'planCode'),
            $billingPlanId > 0 && $periodStart !== '' && $periodEnd !== '',
        );
        if ($exactMatch) {
            return $exactMatch;
        }

        $legacyQuery = AccessPayment::query()->where('user_id', $userId);
        if ($billingPlanId > 0) {
            $legacyQuery->where('billing_plan_id', $billingPlanId);
        }

        return $this->uniqueAccessPaymentCandidate(
            $legacyQuery,
            'legacy_user_plan',
            compact('userId', 'providerInvoiceId', 'providerSubscriptionId', 'accessPaymentId', 'billingPlanId', 'planCode'),
            $providerInvoiceId === '' && $providerSubscriptionId === '' && $providerCheckoutId === '',
        );
    }

    private function uniqueAccessPaymentCandidate($query, string $strategy, array $context, bool $enabled = true): ?AccessPayment
    {
        if (! $enabled) {
            return null;
        }

        $matches = $query->latest('id')->limit(2)->get();
        if ($matches->count() === 1) {
            return $matches->first();
        }

        if ($matches->count() > 1) {
            Log::warning('Stripe webhook no eligio access_payment por candidatos ambiguos.', [
                'event_id' => $this->currentWebhookEventId,
                'event_type' => $this->currentWebhookEventType,
                'strategy' => $strategy,
                'candidate_ids' => $matches->pluck('id')->all(),
                ...$context,
            ]);
        }

        return null;
    }

    private function resolveAccessSubscriptionUserId(array $metadata, string $providerSubscriptionId = '', string $providerCustomerId = ''): int
    {
        $userId = (int) ($metadata['user_id'] ?? 0);
        if ($userId > 0) {
            return $userId;
        }

        if ($providerSubscriptionId === '' && $providerCustomerId === '') {
            return 0;
        }

        return (int) Usuario::query()
            ->when($providerSubscriptionId !== '', fn ($query) => $query->where('provider_subscription_id', $providerSubscriptionId))
            ->when($providerCustomerId !== '', fn ($query) => $query->orWhere('provider_customer_id', $providerCustomerId))
            ->value('id');
    }

    private function syncClientAccessSubscriptionPaidState(
        AccessPayment $payment,
        string $providerSubscriptionId,
        string $providerCustomerId,
        string $providerInvoiceId,
        string $providerPaymentId,
        float $amount,
        string $currency,
        string $periodStart,
        string $periodEnd,
        array $gatewayPayload,
    ): void {
        DB::transaction(function () use ($payment, $providerSubscriptionId, $providerCustomerId, $providerInvoiceId, $providerPaymentId, $amount, $currency, $periodStart, $periodEnd, $gatewayPayload) {
            $payment = AccessPayment::query()->whereKey($payment->id)->lockForUpdate()->first() ?? $payment;
            Usuario::query()->whereKey($payment->user_id)->lockForUpdate()->first();
            $mergedGatewayPayload = is_array($payment->gateway_response) ? $payment->gateway_response : [];
            $mergedGatewayPayload = array_merge($mergedGatewayPayload, [
                'invoice' => $gatewayPayload,
                'subscription' => array_merge(
                    is_array($mergedGatewayPayload['subscription'] ?? null) ? $mergedGatewayPayload['subscription'] : [],
                    [
                        'status' => 'active',
                        'cancel_at_period_end' => false,
                        'current_period_start' => $periodStart,
                        'current_period_end' => $periodEnd,
                        'provider_subscription_id' => $providerSubscriptionId,
                        'provider_customer_id' => $providerCustomerId,
                        'source' => 'invoice_payment_succeeded',
                        'synced_at' => now()->toIso8601String(),
                    ],
                ),
            ]);

            $payment->update([
                'status' => 'paid',
                'provider_subscription_id' => $providerSubscriptionId ?: $payment->provider_subscription_id,
                'provider_customer_id' => $providerCustomerId ?: $payment->provider_customer_id,
                'provider_invoice_id' => $providerInvoiceId ?: $payment->provider_invoice_id,
                'provider_payment_id' => $providerPaymentId ?: $payment->provider_payment_id,
                'amount' => $amount > 0 ? $amount : $payment->amount,
                'currency' => $currency ?: $payment->currency,
                'billing_period_start' => $periodStart,
                'billing_period_end' => $periodEnd,
                'failure_reason' => null,
                'grace_period_ends_at' => null,
                'paid_at' => now(),
                'gateway_response' => $mergedGatewayPayload,
            ]);

            DB::table('users')
                ->where('id', $payment->user_id)
                ->where(function ($query) use ($payment) {
                    $query->whereNull('access_payment_id')
                        ->orWhere('access_payment_id', '<=', $payment->id);
                })
                ->update([
                    'access_status' => 'active',
                    'has_paid_access' => true,
                    'paid_access_at' => now(),
                    'access_expires_at' => Carbon::parse($periodEnd)->endOfDay(),
                    'grace_period_ends_at' => null,
                    'next_retry_at' => null,
                    'provider_subscription_id' => $providerSubscriptionId ?: DB::raw('provider_subscription_id'),
                    'provider_customer_id' => $providerCustomerId ?: DB::raw('provider_customer_id'),
                    'access_payment_id' => $payment->id,
                    'updated_at' => now(),
                ]);
        });

        $freshPayment = $payment->fresh();
        if ($freshPayment) {
            $user = Usuario::query()->find($freshPayment->user_id);
            if ($user && $this->billingConsistencyServicio->markCompletedPendingPlanChangeIfPaid($user, $freshPayment)) {
                Log::info('client_access_plan_change_completed', [
                    'event_id' => $this->currentWebhookEventId,
                    'event_type' => $this->currentWebhookEventType,
                    'user_id' => $user->id,
                    'access_payment_id' => $freshPayment->id,
                    'billing_plan_id' => $freshPayment->billing_plan_id,
                    'provider_invoice_id' => $freshPayment->provider_invoice_id,
                    'provider_subscription_id' => $freshPayment->provider_subscription_id,
                    'old_status' => 'ready_for_checkout',
                    'new_status' => 'completed',
                ]);
            }
        }
    }

    private function accessPaymentStatusPrecedence(string $status): int
    {
        return match (strtolower($status)) {
            'pending' => 10,
            'processing', 'payment_pending' => 20,
            'failed', 'requires_payment_method', 'requires_confirmation', 'requires_action' => 30,
            'past_due' => 40,
            'cancelled', 'canceled', 'expired' => 45,
            'paid', 'succeeded', 'completed' => 100,
            default => 0,
        };
    }

    private function syncClientAccessSubscriptionSnapshot(
        int $userId,
        string $providerSubscriptionId,
        string $providerCustomerId,
        object $subscriptionPayload,
        ?AccessPayment $payment,
        string $source,
    ): void {
        $status = strtolower((string) ($subscriptionPayload->status ?? ''));
        $cancelAtPeriodEnd = (bool) ($subscriptionPayload->cancel_at_period_end ?? in_array($status, ['canceled', 'cancelled'], true));
        $periodStart = ! empty($subscriptionPayload->current_period_start)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_start)->toDateString()
            : $payment?->billing_period_start?->toDateString();
        $periodEnd = ! empty($subscriptionPayload->current_period_end)
            ? Carbon::createFromTimestamp((int) $subscriptionPayload->current_period_end)->toDateString()
            : $payment?->billing_period_end?->toDateString();
        $periodStillActive = $periodEnd && Carbon::parse($periodEnd)->endOfDay()->isFuture();
        $snapshot = [
            'status' => $status,
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'provider_subscription_id' => $providerSubscriptionId,
            'provider_customer_id' => $providerCustomerId,
            'source' => $source,
            'synced_at' => now()->toIso8601String(),
        ];

        DB::transaction(function () use ($userId, $providerSubscriptionId, $providerCustomerId, $subscriptionPayload, $payment, $status, $periodEnd, $periodStillActive, $snapshot) {
            if ($payment) {
                $gatewayResponse = is_array($payment->gateway_response) ? $payment->gateway_response : [];
                $existingSubscription = is_array($gatewayResponse['subscription'] ?? null)
                    ? $gatewayResponse['subscription']
                    : [];
                $gatewayResponse['subscription'] = array_merge($existingSubscription, $snapshot);
                $gatewayResponse['subscription_payload'] = json_decode(json_encode($subscriptionPayload), true);

                $payment->update([
                    'provider_subscription_id' => $providerSubscriptionId ?: $payment->provider_subscription_id,
                    'provider_customer_id' => $providerCustomerId ?: $payment->provider_customer_id,
                    'billing_period_end' => $periodEnd ?: $payment->billing_period_end,
                    'gateway_response' => $gatewayResponse,
                ]);
            }

            $updates = [
                'provider_subscription_id' => $providerSubscriptionId ?: DB::raw('provider_subscription_id'),
                'provider_customer_id' => $providerCustomerId ?: DB::raw('provider_customer_id'),
                'access_expires_at' => $periodEnd ? Carbon::parse($periodEnd)->endOfDay() : DB::raw('access_expires_at'),
                'updated_at' => now(),
            ];

            if (in_array($status, ['active', 'trialing'], true)) {
                $updates['access_status'] = 'active';
                $updates['has_paid_access'] = true;
                $updates['grace_period_ends_at'] = null;
                $updates['next_retry_at'] = null;
            } elseif ($status === 'past_due') {
                $updates['access_status'] = 'past_due';
                $updates['has_paid_access'] = true;
                $updates['grace_period_ends_at'] = DB::raw('coalesce(grace_period_ends_at, \''.now()->addDays(7)->toDateTimeString().'\')');
            } elseif (in_array($status, ['canceled', 'cancelled', 'deleted', 'incomplete_expired'], true)) {
                $updates['access_status'] = $periodStillActive ? 'active' : 'expired';
                $updates['has_paid_access'] = $periodStillActive;
                $updates['grace_period_ends_at'] = null;
                $updates['next_retry_at'] = null;
            }

            DB::table('users')->where('id', $userId)->update($updates);
        });
    }

    private function createAccessNotification(int $userId, string $type, string $title, string $message, array $data = []): void
    {
        if ($userId <= 0) {
            return;
        }

        Notificacion::create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $data,
        ]);
    }

    private function extractMetadata(object $payload): array
    {
        $candidates = [
            json_decode(json_encode($payload->metadata ?? []), true) ?: [],
            Arr::get(json_decode(json_encode($payload), true), 'subscription_details.metadata', []),
            Arr::get(json_decode(json_encode($payload), true), 'parent.subscription_details.metadata', []),
            Arr::get(json_decode(json_encode($payload), true), 'lines.data.0.metadata', []),
            Arr::get(json_decode(json_encode($payload), true), 'lines.data.0.parent.subscription_item_details.subscription_item.metadata', []),
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && $candidate !== []) {
                return $candidate;
            }
        }

        $payloadArray = json_decode(json_encode($payload), true);
        $subscriptionId = trim((string) Arr::get($payloadArray, 'subscription', ''));
        if ($subscriptionId === '') {
            $payloadId = trim((string) Arr::get($payloadArray, 'id', ''));
            $subscriptionId = str_starts_with($payloadId, 'sub_') ? $payloadId : '';
        }

        if ($subscriptionId !== '' && config('services.stripe.secret')) {
            try {
                Stripe::setApiKey((string) config('services.stripe.secret'));
                $subscription = Subscription::retrieve($subscriptionId);
                $subscriptionMetadata = json_decode(json_encode($subscription->metadata ?? []), true) ?: [];
                if ($subscriptionMetadata !== []) {
                    return $subscriptionMetadata;
                }
            } catch (Throwable $exception) {
                Log::warning('No fue posible recuperar metadata de Stripe Subscription.', [
                    'subscription_id' => $subscriptionId,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return [];
    }

    private function extractInvoicePeriodDate(object $invoice, string $edge): ?string
    {
        $timestamp = Arr::get(json_decode(json_encode($invoice), true), "lines.data.0.period.$edge");
        if (! $timestamp) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $timestamp)->toDateString();
    }

    private function auditWebhookAction(
        ?int $userId,
        string $action,
        string $description,
        array $newValues = [],
        ?array $oldValues = null,
    ): void {
        $payload = array_filter([
            'stripe_event_id' => $this->currentWebhookEventId,
            'stripe_event_type' => $this->currentWebhookEventType,
            ...$newValues,
        ], static fn ($value) => $value !== null && $value !== '');

        $this->writeAuditEntry(
            $userId,
            $action,
            'reservation_payments',
            $description,
            [
                'old_values' => $oldValues,
                'new_values' => $payload,
            ],
            $this->currentWebhookIpAddress,
            $this->currentWebhookUserAgent,
        );
    }

    private function markFlightRequestPaymentFailure(
        string $checkoutSessionId,
        ?string $paymentIntentId,
        int $flightRequestId,
        string $status,
        string $paymentStatus,
        string $reason,
    ): void {
        $paymentQuery = Pago::query()->where('provider', 'stripe');
        $paymentIntentId = trim((string) $paymentIntentId);
        $checkoutSessionId = trim($checkoutSessionId);

        // A request can have multiple historical payment rows. Its ID is a
        // relationship check only; it must never choose the latest transaction.
        if ($flightRequestId > 0) {
            $paymentQuery->where('flight_request_id', $flightRequestId);
        }
        if ($checkoutSessionId !== '') {
            $paymentQuery->where('stripe_checkout_session_id', $checkoutSessionId);
        }
        if ($paymentIntentId !== '') {
            $paymentQuery->where(function ($query) use ($paymentIntentId) {
                $query->where('stripe_payment_intent_id', $paymentIntentId)
                    ->orWhere('transaction_reference', $paymentIntentId);
            });
        }
        if ($checkoutSessionId === '' && $paymentIntentId === '') {
            $this->auditWebhookAction(
                null,
                'stripe_webhook_invalid_metadata',
                'Stripe envio un evento de fallo sin un identificador financiero exacto.',
                [
                    'checkout_session_id' => $checkoutSessionId,
                    'payment_intent_id' => $paymentIntentId,
                    'result' => 'ignored',
                ],
            );

            return;
        }

        $payments = $paymentQuery->limit(2)->get();
        if ($payments->count() !== 1) {
            $this->auditWebhookAction(
                null,
                'stripe_webhook_invalid_metadata',
                'Stripe envio un evento de fallo sin una transaccion unica que coincida con sus identificadores.',
                [
                    'checkout_session_id' => $checkoutSessionId,
                    'payment_intent_id' => $paymentIntentId,
                    'flight_request_id' => $flightRequestId,
                    'result' => 'ignored',
                ],
            );

            return;
        }

        $payment = $payments->first();
        $storedIntentId = trim((string) $payment->stripe_payment_intent_id);
        $intentMatches = $paymentIntentId === ''
            || $storedIntentId === $paymentIntentId
            || ($storedIntentId === '' && trim((string) $payment->transaction_reference) === $paymentIntentId);
        $checkoutMatches = $checkoutSessionId === ''
            || trim((string) $payment->stripe_checkout_session_id) === $checkoutSessionId;
        if (! $intentMatches || ! $checkoutMatches) {
            $this->auditWebhookAction(
                $payment->user_id,
                'stripe_webhook_invalid_metadata',
                'Stripe envio identificadores que no coinciden con el mismo Pago.',
                ['payment_id' => $payment->id, 'checkout_session_id' => $checkoutSessionId,
                    'payment_intent_id' => $paymentIntentId, 'result' => 'ignored'],
            );

            return;
        }

        $flightRequest = $payment->flightRequest;
        $reservation = $payment->reservation;
        if (! $flightRequest || ! $reservation
            || (int) $reservation->flight_request_id !== (int) $flightRequest->id) {
            $this->auditWebhookAction(
                $payment->user_id,
                'stripe_webhook_invalid_metadata',
                'Stripe envio un evento de fallo con relaciones de pago inconsistentes.',
                ['payment_id' => $payment->id, 'checkout_session_id' => $checkoutSessionId,
                    'payment_intent_id' => $paymentIntentId, 'result' => 'ignored'],
            );

            return;
        }

        $oldValues = [
            'payment_status' => $payment?->status,
            'flight_request_payment_status' => $flightRequest?->payment_status,
            'flight_request_status' => $flightRequest?->status,
            'workflow_status' => $flightRequest?->workflow_status,
            'reservation_status' => $reservation?->status,
        ];

        $alreadyConfirmed = strtolower(trim((string) ($payment?->status ?? ''))) === 'paid'
            || strtolower(trim((string) ($flightRequest?->payment_status ?? ''))) === 'paid'
            || strtolower(trim((string) ($reservation?->status ?? ''))) === 'confirmed';

        if ($paymentStatus !== 'refunded' && $alreadyConfirmed) {
            $this->auditWebhookAction(
                $payment?->user_id ?? $flightRequest?->client_id,
                'stripe_webhook_out_of_order_ignored',
                'Stripe envio un evento tardio que no pudo revertir un pago ya confirmado.',
                [
                    'checkout_session_id' => $checkoutSessionId,
                    'payment_intent_id' => $paymentIntentId,
                    'flight_request_id' => $flightRequest?->id,
                    'reservation_id' => $reservation?->id,
                    'attempted_payment_status' => $paymentStatus,
                    'attempted_status' => $status,
                    'result' => 'ignored',
                ],
                $oldValues,
            );

            return;
        }

        if ($payment) {
            $payment->update([
                'status' => $status,
                'failure_reason' => $reason,
                'stripe_payment_intent_id' => $paymentIntentId ?: $payment->stripe_payment_intent_id,
                'paid_at' => null,
            ]);
        }

        if ($flightRequest) {
            $currentRequestStatus = strtolower(trim((string) ($flightRequest->status ?? '')));
            $currentWorkflowStatus = strtolower(trim((string) ($flightRequest->workflow_status ?? '')));

            $flightRequest->update([
                'payment_status' => $paymentStatus,
                'stripe_payment_intent_id' => $paymentIntentId ?: $flightRequest->stripe_payment_intent_id,
                'workflow_status' => in_array($currentWorkflowStatus, ['cancelled', 'cancelada', 'completed', 'finalizada'], true)
                    ? $flightRequest->workflow_status
                    : 'pago pendiente',
                'status' => in_array($currentRequestStatus, ['cancelled', 'cancelada', 'completed', 'finalizada'], true)
                    ? $flightRequest->status
                    : 'reserved',
            ]);
        }

        if ($reservation && in_array($paymentStatus, ['cancelled', 'failed', 'refunded'], true)) {
            $currentReservationStatus = strtolower(trim((string) ($reservation->status ?? '')));
            if (! in_array($currentReservationStatus, ['cancelled', 'canceled', 'completed', 'finalizada'], true)) {
                $reservation->update([
                    'status' => 'pending_payment',
                ]);
            }

            $this->aircraftAvailabilityService->releaseReservationBlock($reservation->fresh(['flightRequest', 'latestPayment']));
        }

        $newValues = [
            'payment_id' => $payment?->id,
            'flight_request_id' => $flightRequest?->id,
            'reservation_id' => $reservation?->id,
            'payment_status' => $payment?->fresh()?->status,
            'flight_request_payment_status' => $flightRequest?->fresh()?->payment_status,
            'flight_request_status' => $flightRequest?->fresh()?->status,
            'workflow_status' => $flightRequest?->fresh()?->workflow_status,
            'reservation_status' => $reservation?->fresh()?->status,
            'reason' => $reason,
            'result' => 'applied',
        ];

        $action = match ($paymentStatus) {
            'failed' => 'stripe_webhook_payment_failed',
            'cancelled' => 'stripe_webhook_payment_cancelled',
            'refunded' => 'stripe_webhook_payment_refunded',
            default => 'stripe_webhook_payment_updated',
        };

        $description = match ($paymentStatus) {
            'failed' => 'Stripe marco un pago de reserva como fallido.',
            'cancelled' => 'Stripe marco un pago de reserva como cancelado.',
            'refunded' => 'Stripe marco un pago de reserva como reembolsado.',
            default => 'Stripe actualizo el estado de un pago de reserva.',
        };

        $this->auditWebhookAction(
            $payment?->user_id ?? $flightRequest?->client_id,
            $action,
            $description,
            $newValues,
            $oldValues,
        );
    }
}
