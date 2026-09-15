<?php

namespace App\Http\Controladores\RedAviation;

use App\Http\Controladores\ControladorBase;
use App\Modelos\AccessPayment;
use App\Modelos\Usuario;
use App\Servicios\Billing\BillingPlanServicio;
use App\Servicios\Pagos\PaymentFeeCalculationServicio;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Stripe\BillingPortal\Session as BillingPortalSession;
use Stripe\Checkout\Session;
use Stripe\Invoice;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

class ClientAccessBillingControlador extends ControladorBase
{
    public function __construct(
        private readonly BillingPlanServicio $billingPlanServicio,
        private readonly PaymentFeeCalculationServicio $paymentFeeCalculationServicio,
    ) {
    }

    public function status(Request $request)
    {
        $user = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);
        $latestPayment = $this->latestPaymentForUser($user);
        if ($latestPayment && $this->paymentCanBeSyncedFromCheckout($latestPayment)) {
            try {
                $latestPayment = $this->syncCheckoutSubscriptionStatus(
                    $latestPayment,
                    (string) $latestPayment->provider_checkout_id,
                );
                $user = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);
            } catch (\Throwable) {
                // El estado debe seguir respondiendo aun si Stripe no esta disponible.
            }
        }

        $paymentPreview = $this->resolveAccessPaymentPreview();

        return $this->ok([
            'access' => $this->buildAccessPayload($user, $latestPayment, $paymentPreview),
            'latest_payment' => $this->serializeAccessPayment($latestPayment),
            'payment_preview' => $paymentPreview,
        ]);
    }

    public function subscription(Request $request)
    {
        $user = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);
        $latestPayment = $this->latestPaymentForUser($user);

        if ($request->boolean('refresh') && $user->provider_subscription_id && config('services.stripe.secret')) {
            try {
                Stripe::setApiKey((string) config('services.stripe.secret'));
                $subscription = StripeSubscription::retrieve((string) $user->provider_subscription_id);
                $latestPayment = $this->persistSubscriptionSnapshot(
                    user: $user,
                    subscription: $subscription,
                    source: 'client_access_subscription_status_refresh',
                    payment: $latestPayment,
                );
                $user = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);
            } catch (\Throwable $exception) {
                Log::warning('client_access_subscription_refresh_failed', [
                    'user_id' => $user->id,
                    'provider_subscription_id' => $user->provider_subscription_id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $this->ok([
            'subscription' => $this->buildSubscriptionPayload($user, $latestPayment),
            'access' => $this->buildAccessPayload($user, $latestPayment),
        ]);
    }

    public function cancelSubscription(Request $request)
    {
        if ($response = $this->ensureStripeIsConfigured()) {
            return $response;
        }

        $user = $request->user()->fresh();
        abort_if(! $user->provider_subscription_id, 409, 'No encontramos una suscripcion Stripe activa para cancelar renovacion.');

        Stripe::setApiKey((string) config('services.stripe.secret'));
        $subscription = StripeSubscription::update((string) $user->provider_subscription_id, [
            'cancel_at_period_end' => true,
        ]);

        $latestPayment = $this->persistSubscriptionSnapshot(
            user: $user,
            subscription: $subscription,
            source: 'client_access_subscription_cancel_requested',
            payment: $this->latestPaymentForUser($user),
        );

        Log::info('client_access_subscription_cancel_requested', [
            'user_id' => $user->id,
            'billing_plan_id' => $latestPayment?->billing_plan_id,
            'access_payment_id' => $latestPayment?->id,
            'provider_subscription_id' => (string) ($subscription->id ?? $user->provider_subscription_id),
            'status' => (string) ($subscription->status ?? ''),
            'cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? true),
            'period_end' => $this->timestampToIso($subscription->current_period_end ?? null),
        ]);

        $freshUser = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);

        return $this->ok([
            'subscription' => $this->buildSubscriptionPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'access' => $this->buildAccessPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'message' => 'La renovacion automatica fue cancelada. El acceso permanece activo hasta el fin del periodo pagado.',
        ]);
    }

    public function resumeSubscription(Request $request)
    {
        if ($response = $this->ensureStripeIsConfigured()) {
            return $response;
        }

        $user = $request->user()->fresh();
        abort_if(! $user->provider_subscription_id, 409, 'No encontramos una suscripcion Stripe para reactivar renovacion.');
        abort_if($user->access_expires_at && Carbon::parse($user->access_expires_at)->isPast(), 409, 'La suscripcion ya termino. Crea un checkout nuevo.');

        Stripe::setApiKey((string) config('services.stripe.secret'));
        $subscription = StripeSubscription::update((string) $user->provider_subscription_id, [
            'cancel_at_period_end' => false,
        ]);

        $latestPayment = $this->persistSubscriptionSnapshot(
            user: $user,
            subscription: $subscription,
            source: 'client_access_subscription_resume_requested',
            payment: $this->latestPaymentForUser($user),
        );

        Log::info('client_access_subscription_resume_requested', [
            'user_id' => $user->id,
            'billing_plan_id' => $latestPayment?->billing_plan_id,
            'access_payment_id' => $latestPayment?->id,
            'provider_subscription_id' => (string) ($subscription->id ?? $user->provider_subscription_id),
            'status' => (string) ($subscription->status ?? ''),
            'cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? false),
            'period_end' => $this->timestampToIso($subscription->current_period_end ?? null),
        ]);

        $freshUser = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);

        return $this->ok([
            'subscription' => $this->buildSubscriptionPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'access' => $this->buildAccessPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'message' => 'La renovacion automatica fue reactivada.',
        ]);
    }

    public function changeSubscriptionPlan(Request $request)
    {
        if ($response = $this->ensureStripeIsConfigured()) {
            return $response;
        }

        $data = $request->validate([
            'billing_plan_id' => ['nullable', 'integer', 'min:1'],
            'plan_code' => ['nullable', 'string', 'max:100'],
        ]);
        abort_if(
            empty($data['billing_plan_id']) && trim((string) ($data['plan_code'] ?? '')) === '',
            422,
            'Selecciona el plan destino.'
        );

        $user = $request->user()->fresh();
        $latestPayment = $this->latestPaymentForUser($user);
        abort_if(! $user->provider_subscription_id, 409, 'No encontramos una suscripcion Stripe activa para programar cambio.');
        abort_if(! $latestPayment?->billingPlan, 409, 'No encontramos el plan actual de la suscripcion.');

        $targetPlan = $this->billingPlanServicio->resolvePlanForCheckout(
            isset($data['billing_plan_id']) ? (int) $data['billing_plan_id'] : null,
            $data['plan_code'] ?? null,
        );
        abort_if((int) $targetPlan->id === (int) $latestPayment->billing_plan_id, 422, 'El plan destino ya es el plan actual.');

        $currentPeriodEnd = $this->resolveSubscriptionPeriodEnd($user, $latestPayment);
        abort_if(! $currentPeriodEnd || $currentPeriodEnd->isPast(), 409, 'La suscripcion actual ya termino. Crea un checkout nuevo.');

        $existingChange = $this->pendingPlanChangeFromPayment($latestPayment);
        if (
            ($existingChange['status'] ?? '') === 'scheduled' &&
            (int) ($existingChange['billing_plan_id'] ?? 0) === (int) $targetPlan->id
        ) {
            return $this->ok([
                'subscription' => $this->buildSubscriptionPayload($user, $latestPayment),
                'access' => $this->buildAccessPayload($user, $latestPayment),
                'message' => 'El cambio de plan ya estaba programado.',
            ]);
        }

        Stripe::setApiKey((string) config('services.stripe.secret'));
        $subscription = StripeSubscription::update((string) $user->provider_subscription_id, [
            'cancel_at_period_end' => true,
        ]);

        $latestPayment = $this->persistSubscriptionSnapshot(
            user: $user,
            subscription: $subscription,
            source: 'client_access_plan_change_requested',
            payment: $latestPayment,
            pendingPlanChange: [
                'billing_plan_id' => $targetPlan->id,
                'plan_code' => $targetPlan->code,
                'status' => 'scheduled',
                'requested_at' => now()->toIso8601String(),
                'effective_at' => $currentPeriodEnd->toDateString(),
            ],
            terminationReason: 'plan_change',
        );

        Log::info('client_access_plan_change_requested', [
            'user_id' => $user->id,
            'current_plan_id' => $latestPayment?->billing_plan_id,
            'target_plan_id' => $targetPlan->id,
            'provider_subscription_id' => $user->provider_subscription_id,
            'requested_at' => now()->toIso8601String(),
            'effective_at' => $currentPeriodEnd->toDateString(),
            'status' => 'scheduled',
        ]);

        $freshUser = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);

        return $this->ok([
            'subscription' => $this->buildSubscriptionPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'access' => $this->buildAccessPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'message' => 'El cambio de plan fue programado para el final del periodo actual.',
        ]);
    }

    public function cancelSubscriptionPlanChange(Request $request)
    {
        if ($response = $this->ensureStripeIsConfigured()) {
            return $response;
        }

        $user = $request->user()->fresh();
        $latestPayment = $this->latestPaymentForUser($user);
        $pendingChange = $this->pendingPlanChangeFromPayment($latestPayment);
        abort_if(! $user->provider_subscription_id || ! $latestPayment, 409, 'No encontramos una suscripcion activa.');
        abort_if(($pendingChange['status'] ?? '') !== 'scheduled', 409, 'No hay un cambio de plan programado para cancelar.');

        $currentPeriodEnd = $this->resolveSubscriptionPeriodEnd($user, $latestPayment);
        abort_if(! $currentPeriodEnd || $currentPeriodEnd->isPast(), 409, 'El periodo actual ya termino.');

        Stripe::setApiKey((string) config('services.stripe.secret'));
        $subscription = StripeSubscription::update((string) $user->provider_subscription_id, [
            'cancel_at_period_end' => false,
        ]);

        $latestPayment = $this->persistSubscriptionSnapshot(
            user: $user,
            subscription: $subscription,
            source: 'client_access_plan_change_cancelled',
            payment: $latestPayment,
            pendingPlanChange: null,
            terminationReason: null,
        );

        Log::info('client_access_plan_change_cancelled', [
            'user_id' => $user->id,
            'current_plan_id' => $latestPayment?->billing_plan_id,
            'target_plan_id' => (int) ($pendingChange['billing_plan_id'] ?? 0),
            'provider_subscription_id' => $user->provider_subscription_id,
            'status' => 'cancelled',
        ]);

        $freshUser = $request->user()->fresh(['demo', 'activeSuscripcion.plan']);

        return $this->ok([
            'subscription' => $this->buildSubscriptionPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'access' => $this->buildAccessPayload($freshUser, $latestPayment?->fresh('billingPlan')),
            'message' => 'El cambio de plan fue cancelado y la renovacion actual quedo activa.',
        ]);
    }

    public function create(Request $request)
    {
        if ($response = $this->ensureStripeIsConfigured()) {
            return $response;
        }

        $user = $request->user()->fresh();
        $data = $request->validate([
            'intent' => ['nullable', 'string', 'in:checkout,manage'],
            'success_url' => ['nullable', 'string', 'max:2048'],
            'cancel_url' => ['nullable', 'string', 'max:2048'],
            'return_url' => ['nullable', 'string', 'max:2048'],
            'contact_email' => ['nullable', 'string', 'max:255'],
            'billing_plan_id' => ['nullable', 'integer'],
            'plan_code' => ['nullable', 'string', 'max:100'],
        ]);
        $intent = strtolower((string) ($data['intent'] ?? 'checkout'));
        $contactEmail = $request->input('contact_email')
            ?: $request->user()?->email;

        Validator::make(
            ['contact_email' => $contactEmail],
            [
                'contact_email' => ['required', 'email:rfc'],
            ]
        )->validate();

        $data['contact_email'] = (string) $contactEmail;
        $this->assertAllowedReturnUrl($data['success_url'] ?? null);
        $this->assertAllowedReturnUrl($data['cancel_url'] ?? null);
        $this->assertAllowedReturnUrl($data['return_url'] ?? null);

        if ($intent === 'manage' && ($portal = $this->createBillingPortalIfAvailable($user, $data))) {
            return $this->ok($portal);
        }

        if ($this->hasBlockingActiveAccess($user) || $this->hasAnyActiveAccess($user)) {
            return $this->ok([
                'already_active' => true,
                'success' => true,
                'message' => 'El cliente ya cuenta con una suscripcion comercial activa.',
                'access' => $this->buildAccessPayload($user),
                'latest_payment' => $this->serializeAccessPayment($this->latestPaymentForUser($user)),
            ]);
        }

        if ($intent !== 'manage' && $this->requiresBillingPortalManagement($user)) {
            return $this->ok([
                'success' => true,
                'management_required' => true,
                'message' => 'La suscripcion existente debe administrarse desde Facturacion o Metodo de pago.',
                'access' => $this->buildAccessPayload($user),
                'latest_payment' => $this->serializeAccessPayment($this->latestPaymentForUser($user)),
            ]);
        }

        $latestPayment = $this->latestPaymentForUser($user);
        if ($latestPayment && $this->paymentCanBeSyncedFromCheckout($latestPayment)) {
            try {
                $latestPayment = $this->syncCheckoutSubscriptionStatus(
                    $latestPayment,
                    (string) $latestPayment->provider_checkout_id,
                );
                $user = $request->user()->fresh();
            } catch (\Throwable) {
                // Si Stripe no responde, seguimos con el snapshot local.
            }
        }

        $plan = $this->billingPlanServicio->resolvePlanForCheckout(
            isset($data['billing_plan_id']) ? (int) $data['billing_plan_id'] : null,
            $data['plan_code'] ?? null,
        );

        $accessPayload = $this->buildAccessPayload($user, $latestPayment);
        $existingCheckoutUrl = trim((string) data_get($latestPayment?->gateway_response, 'checkout_url', ''));
        if (
            $latestPayment &&
            (int) $latestPayment->billing_plan_id === (int) $plan->id &&
            in_array((string) $latestPayment->status, ['pending', 'processing', 'payment_pending'], true) &&
            trim((string) $latestPayment->provider_checkout_id) !== '' &&
            $this->isStripeHostedUrl($existingCheckoutUrl) &&
            $this->checkoutCanBeReused($accessPayload)
        ) {
            return $this->ok([
                'success' => true,
                'reused_checkout' => true,
                'access_status' => $accessPayload['status'] ?? null,
                'access' => $accessPayload,
                'payment' => $this->serializeAccessPayment($latestPayment),
                'checkout_url' => $existingCheckoutUrl,
                'checkoutUrl' => $existingCheckoutUrl,
                'checkout_session_id' => $latestPayment->provider_checkout_id,
                'checkoutSessionId' => $latestPayment->provider_checkout_id,
            ]);
        }

        $baseAmount = $this->billingPlanServicio->amountForPlan($plan);

        $pricing = $this->paymentFeeCalculationServicio->membershipBreakdown($baseAmount);
        $amount = (float) $pricing['total_amount'];

        Stripe::setApiKey((string) config('services.stripe.secret'));

        [$periodStart, $periodEnd] = $this->resolveAccessPeriodForPlan($plan);
        $payment = DB::transaction(function () use ($user, $plan, $amount, $periodStart, $periodEnd, $pricing) {
            Usuario::query()->whereKey($user->id)->lockForUpdate()->first();

            $existingPayment = AccessPayment::query()
                ->where('user_id', $user->id)
                ->where('billing_plan_id', $plan->id)
                ->whereIn('status', ['pending', 'processing', 'payment_pending'])
                ->whereNull('provider_checkout_id')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($existingPayment) {
                return $existingPayment;
            }

            return $this->createPendingPayment(
                userId: $user->id,
                planId: $plan->id,
                amount: $amount,
                currency: strtoupper((string) ($plan->currency ?: 'USD')),
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                pricing: $pricing,
            );
        });

        $successUrl = $data['success_url']
            ?? rtrim((string) config('services.stripe.frontend_url'), '/').'/cliente/pago?checkout=success&session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = $data['cancel_url']
            ?? rtrim((string) config('services.stripe.frontend_url'), '/').'/cliente/pago?checkout=cancelled';

        $metadata = [
            'billing_context' => 'client_access_subscription',
            'user_id' => (string) $user->id,
            'access_payment_id' => (string) $payment->id,
            'billing_plan_id' => (string) $plan->id,
            'plan_code' => (string) $plan->code,
            'payment_type' => 'commercial_access',
            'purpose' => 'account_activation',
            'access_payment' => 'true',
        ];

        Log::info('client_access_checkout_creating', [
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'plan_code' => $plan->code,
            'billing_cycle' => $plan->billing_cycle,
            'access_payment_id' => $payment->id,
        ]);

        $sessionPayload = [
            'mode' => 'subscription',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => (string) $payment->id,
            'metadata' => $metadata,
            'line_items' => [$this->buildCheckoutLineItem($plan, $amount)],
            'subscription_data' => [
                'metadata' => $metadata,
            ],
        ];

        if ($user->provider_customer_id) {
            $sessionPayload['customer'] = (string) $user->provider_customer_id;
        } else {
            $sessionPayload['customer_email'] = $data['contact_email'] ?? $user->email;
        }

        $stripeIdempotencyKey = sprintf('client-access-checkout:%d:%d:%d', $user->id, $plan->id, $payment->id);
        $session = Session::create($sessionPayload, [
            'idempotency_key' => $stripeIdempotencyKey,
        ]);

        Log::info('client_access_checkout_created', [
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'plan_code' => $plan->code,
            'billing_cycle' => $plan->billing_cycle,
            'access_payment_id' => $payment->id,
            'provider_checkout_id' => $session->id,
            'provider_subscription_id' => (string) ($session->subscription ?? ''),
            'stripe_idempotency_key' => $stripeIdempotencyKey,
        ]);

        $payment->update([
            'provider_checkout_id' => $session->id,
            'gateway_response' => [
                'pricing' => $pricing,
                'source' => 'client_access_subscription_checkout_created',
                'checkout_url' => $session->url,
                'stripe_idempotency_key' => $stripeIdempotencyKey,
                'stripe_payload' => json_decode(json_encode($session), true),
            ],
        ]);

        DB::table('users')->where('id', $user->id)->update([
            'access_status' => 'payment_pending',
            'access_payment_id' => $payment->id,
            'updated_at' => now(),
        ]);

        $freshUser = $request->user()->fresh();
        $freshPayment = $payment->fresh('billingPlan');
        $freshAccess = $this->buildAccessPayload($freshUser, $freshPayment);

        return $this->ok([
            'success' => true,
            'access_status' => $freshAccess['status'] ?? null,
            'access' => $freshAccess,
            'payment' => $this->serializeAccessPayment($freshPayment),
            'checkout_url' => $session->url,
            'checkoutUrl' => $session->url,
            'checkout_session_id' => $session->id,
            'checkoutSessionId' => $session->id,
        ], 201);
    }

    public function createPaymentIntent(Request $request)
    {
        return response()->json([
            'success' => false,
            'message' => 'El acceso comercial ahora usa Checkout de suscripcion. Utiliza /client/access-payment/create.',
        ], 409);
    }

    public function confirmPaymentIntent(Request $request)
    {
        return response()->json([
            'success' => false,
            'message' => 'La confirmacion manual por PaymentIntent ya no aplica al acceso comercial recurrente.',
        ], 409);
    }

    public function success(Request $request)
    {
        $data = $request->validate([
            'session_id' => ['nullable', 'string', 'max:255'],
            'checkout_session_id' => ['nullable', 'string', 'max:255'],
            'checkoutSessionId' => ['nullable', 'string', 'max:255'],
            'sessionId' => ['nullable', 'string', 'max:255'],
            'stripe_session_id' => ['nullable', 'string', 'max:255'],
        ]);

        $sessionId = $data['session_id']
            ?? $data['checkout_session_id']
            ?? $data['checkoutSessionId']
            ?? $data['sessionId']
            ?? $data['stripe_session_id']
            ?? null;
        $user = $request->user()->fresh();
        $payment = AccessPayment::query()
            ->with('billingPlan:id,code,name,amount,currency')
            ->where('user_id', $user->id)
            ->when($sessionId, fn ($query) => $query->where('provider_checkout_id', $sessionId))
            ->latest('id')
            ->first();

        abort_if(! $payment, 404, 'No encontramos el pago de acceso solicitado.');

        if ($sessionId || $payment->provider_checkout_id) {
            if ($response = $this->ensureStripeIsConfigured()) {
                return $response;
            }

            $payment = $this->syncCheckoutSubscriptionStatus(
                $payment,
                (string) ($sessionId ?: $payment->provider_checkout_id),
            );
        }

        $freshUser = $request->user()->fresh();

        return $this->ok([
            'payment' => $this->serializeAccessPayment($payment->fresh('billingPlan')),
            'access' => $this->buildAccessPayload($freshUser),
        ]);
    }

    public function cancel(Request $request)
    {
        $data = $request->validate([
            'session_id' => ['nullable', 'string', 'max:255'],
            'checkout_session_id' => ['nullable', 'string', 'max:255'],
        ]);

        $sessionId = $data['session_id'] ?? $data['checkout_session_id'] ?? null;
        $user = $request->user()->fresh();
        $payment = AccessPayment::query()
            ->where('user_id', $user->id)
            ->when($sessionId, fn ($query) => $query->where('provider_checkout_id', $sessionId))
            ->latest('id')
            ->first();

        if ($payment && $payment->status === 'pending') {
            $payment->update(['status' => 'cancelled']);
        }

        DB::table('users')->where('id', $user->id)->update([
            'access_status' => $this->resolveCancelledStatus($user),
            'updated_at' => now(),
        ]);

        return $this->ok([
            'message' => 'Flujo de pago de acceso cancelado.',
            'access' => $this->buildAccessPayload($request->user()->fresh()),
        ]);
    }

    public function mobileReturn(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'checkout' => ['nullable', 'string', 'max:32'],
            'session_id' => ['nullable', 'string', 'max:255'],
            'checkout_session_id' => ['nullable', 'string', 'max:255'],
        ]);

        $checkout = strtolower((string) ($data['checkout'] ?? 'success'));
        $sessionId = (string) ($data['session_id'] ?? $data['checkout_session_id'] ?? '');

        $query = http_build_query([
            'checkout' => $checkout === 'cancelled' ? 'cancel' : $checkout,
            'session_id' => $sessionId,
            'refresh' => 'commercial_access',
        ]);

        return redirect()->away('redsky://cliente/pago?'.$query);
    }

    private function ensureStripeIsConfigured(): ?JsonResponse
    {
        if (! config('services.stripe.secret') || ! config('services.stripe.publishable')) {
            return response()->json([
                'success' => false,
                'message' => 'Stripe no esta configurado en el servidor.',
            ], 503);
        }

        return null;
    }

    private function assertAllowedReturnUrl(?string $url): void
    {
        if (! $url) {
            return;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (in_array($scheme, ['http', 'https'], true)) {
            abort_unless(filter_var($url, FILTER_VALIDATE_URL), 422, 'La URL de retorno no es valida.');
            return;
        }

        abort_unless(
            $scheme === 'redsky' && $host === 'cliente',
            422,
            'La URL de retorno movil no esta permitida.'
        );
    }

    private function createBillingPortalIfAvailable(Usuario $user, array $data): ?array
    {
        $manageableStatuses = ['active', 'past_due', 'suspended', 'unpaid'];
        if (! $user->provider_customer_id || ! in_array((string) $user->access_status, $manageableStatuses, true)) {
            return null;
        }

        Stripe::setApiKey((string) config('services.stripe.secret'));
        $returnUrl = $data['return_url']
            ?? $data['success_url']
            ?? rtrim((string) config('services.stripe.frontend_url'), '/').'/cliente/perfil';

        $session = BillingPortalSession::create([
            'customer' => (string) $user->provider_customer_id,
            'return_url' => $returnUrl,
        ]);

        return [
            'success' => true,
            'management_url' => $session->url,
            'managementUrl' => $session->url,
            'portal_session_id' => $session->id,
            'portalSessionId' => $session->id,
            'message' => 'El cliente ya tiene una suscripcion creada. Se genero una sesion del portal de facturacion para administrar su metodo de pago.',
        ];
    }

    private function isStripeHostedUrl(string $url): bool
    {
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $scheme === 'https' && str_ends_with($host, 'stripe.com');
    }

    private function buildCheckoutLineItem($plan, float $amount): array
    {
        return [
            'price_data' => [
                'currency' => strtolower((string) ($plan->currency ?: 'USD')),
                'product_data' => [
                    'name' => $plan->name,
                    'description' => $plan->description,
                ],
                'unit_amount' => (int) round($amount * 100),
                'recurring' => [
                    'interval' => $plan->billing_cycle === 'yearly' ? 'year' : 'month',
                ],
            ],
            'quantity' => 1,
        ];
    }

    private function createPendingPayment(
        int $userId,
        int $planId,
        float $amount,
        string $currency,
        Carbon $periodStart,
        Carbon $periodEnd,
        array $pricing,
    ): AccessPayment {
        return AccessPayment::create([
            'user_id' => $userId,
            'billing_plan_id' => $planId,
            'amount' => $amount,
            'currency' => $currency,
            'billing_period_start' => $periodStart->toDateString(),
            'billing_period_end' => $periodEnd->toDateString(),
            'status' => 'pending',
            'provider' => 'stripe',
            'gateway_response' => [
                'pricing' => $pricing,
            ],
        ]);
    }

    private function resolveAccessPeriodForPlan($plan): array
    {
        $start = now();
        $billingCycle = $this->billingPlanServicio->billingCycleForPlan($plan);
        $end = $billingCycle === 'yearly'
            ? $start->copy()->addYearNoOverflow()
            : $start->copy()->addMonthNoOverflow();

        return [$start, $end];
    }

    private function buildAccessPayload(
        Usuario $user,
        ?AccessPayment $latestPayment = null,
        ?array $paymentPreview = null,
    ): array
    {
        $access = $user->accessStatus()['commercial_access'];

        return array_merge($access, [
            'latest_payment' => $this->serializeAccessPayment($latestPayment ?? $this->latestPaymentForUser($user)),
            'payment_preview' => $paymentPreview ?? $this->resolveAccessPaymentPreview(),
        ]);
    }

    private function buildSubscriptionPayload(Usuario $user, ?AccessPayment $latestPayment = null): array
    {
        $payment = $latestPayment ?? $this->latestPaymentForUser($user);
        $gatewayResponse = is_array($payment?->gateway_response) ? $payment->gateway_response : [];
        $snapshot = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];
        $subscriptionId = (string) ($snapshot['provider_subscription_id'] ?? $payment?->provider_subscription_id ?? $user->provider_subscription_id ?? '');
        $currentPeriodStart = $snapshot['current_period_start'] ?? optional($payment?->billing_period_start)->toDateString();
        $currentPeriodEnd = $snapshot['current_period_end'] ?? optional($payment?->billing_period_end)->toDateString() ?? optional($user->access_expires_at)->toDateString();
        $status = strtolower((string) ($snapshot['status'] ?? $user->access_status ?? ''));
        $cancelAtPeriodEnd = (bool) ($snapshot['cancel_at_period_end'] ?? false);
        $pendingPlanChange = is_array($snapshot['pending_plan_change'] ?? null)
            ? $snapshot['pending_plan_change']
            : null;
        $hasSubscription = $subscriptionId !== '';
        $canManage = $hasSubscription && ! in_array($status, ['canceled', 'cancelled', 'deleted', 'incomplete_expired'], true);

        return [
            'provider_subscription_id' => $subscriptionId,
            'provider_customer_id' => (string) ($snapshot['provider_customer_id'] ?? $payment?->provider_customer_id ?? $user->provider_customer_id ?? ''),
            'plan' => $payment?->billingPlan ? [
                'id' => $payment->billingPlan->id,
                'code' => $payment->billingPlan->code,
                'name' => $payment->billingPlan->name,
                'billing_cycle' => $this->billingPlanServicio->billingCycleForPlan($payment->billingPlan),
            ] : null,
            'status' => $status ?: ($hasSubscription ? 'unknown' : 'legacy_access'),
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'current_period_start' => $currentPeriodStart,
            'current_period_end' => $currentPeriodEnd,
            'next_billing_at' => $cancelAtPeriodEnd ? null : $currentPeriodEnd,
            'auto_renew' => $hasSubscription && $canManage && ! $cancelAtPeriodEnd,
            'termination_reason' => $snapshot['termination_reason'] ?? null,
            'pending_plan_change' => $pendingPlanChange ? [
                ...$pendingPlanChange,
                'plan' => $this->serializePlanSummary((int) ($pendingPlanChange['billing_plan_id'] ?? 0)),
            ] : null,
            'actions' => [
                'can_cancel_renewal' => $canManage && ! $cancelAtPeriodEnd,
                'can_resume_renewal' => $canManage && $cancelAtPeriodEnd && (! $currentPeriodEnd || Carbon::parse($currentPeriodEnd)->isFuture()),
                'can_change_plan' => $canManage && ! $pendingPlanChange && $payment?->billingPlan,
                'can_cancel_plan_change' => $canManage && ($pendingPlanChange['status'] ?? '') === 'scheduled',
            ],
        ];
    }

    private function persistSubscriptionSnapshot(
        Usuario $user,
        object $subscription,
        string $source,
        ?AccessPayment $payment = null,
        ?array $pendingPlanChange = [],
        ?string $terminationReason = '',
    ): ?AccessPayment {
        $targetPayment = $payment ?? $this->latestPaymentForUser($user);
        $periodStart = $this->timestampToDate($subscription->current_period_start ?? null);
        $periodEnd = $this->timestampToDate($subscription->current_period_end ?? null);
        $subscriptionId = (string) ($subscription->id ?? $user->provider_subscription_id ?? '');
        $customerId = (string) ($subscription->customer ?? $user->provider_customer_id ?? '');
        $status = strtolower((string) ($subscription->status ?? ''));
        $cancelAtPeriodEnd = (bool) ($subscription->cancel_at_period_end ?? false);
        $snapshot = [
            'status' => $status,
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'provider_subscription_id' => $subscriptionId,
            'provider_customer_id' => $customerId,
            'source' => $source,
            'synced_at' => now()->toIso8601String(),
        ];
        if ($terminationReason !== '') {
            $snapshot['termination_reason'] = $terminationReason;
        }
        if ($pendingPlanChange !== []) {
            $snapshot['pending_plan_change'] = $pendingPlanChange;
        }

        DB::transaction(function () use ($user, $targetPayment, $snapshot, $subscription, $subscriptionId, $customerId, $periodStart, $periodEnd, $status, $cancelAtPeriodEnd, $source, $pendingPlanChange, $terminationReason) {
            if ($targetPayment) {
                $gatewayResponse = is_array($targetPayment->gateway_response) ? $targetPayment->gateway_response : [];
                $existingSubscription = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];
                $gatewayResponse['subscription'] = array_merge($existingSubscription, $snapshot);
                if ($pendingPlanChange === null) {
                    unset($gatewayResponse['subscription']['pending_plan_change']);
                }
                if ($terminationReason === null) {
                    unset($gatewayResponse['subscription']['termination_reason']);
                }
                $gatewayResponse['subscription_payload'] = json_decode(json_encode($subscription), true);

                $targetPayment->update([
                    'provider_subscription_id' => $subscriptionId ?: $targetPayment->provider_subscription_id,
                    'provider_customer_id' => $customerId ?: $targetPayment->provider_customer_id,
                    'billing_period_start' => $periodStart ?: $targetPayment->billing_period_start,
                    'billing_period_end' => $periodEnd ?: $targetPayment->billing_period_end,
                    'gateway_response' => $gatewayResponse,
                ]);
            }

            $updates = [
                'provider_subscription_id' => $subscriptionId ?: DB::raw('provider_subscription_id'),
                'provider_customer_id' => $customerId ?: DB::raw('provider_customer_id'),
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
                $updates['grace_period_ends_at'] = $user->grace_period_ends_at ?: now()->addDays(7);
            } elseif (in_array($status, ['canceled', 'cancelled', 'deleted', 'incomplete_expired'], true)) {
                $periodStillActive = $periodEnd && Carbon::parse($periodEnd)->endOfDay()->isFuture();
                $updates['access_status'] = $periodStillActive ? 'active' : 'expired';
                $updates['has_paid_access'] = $periodStillActive;
                $updates['grace_period_ends_at'] = null;
                $updates['next_retry_at'] = null;
            }

            DB::table('users')->where('id', $user->id)->update($updates);
        });

        return $targetPayment?->fresh('billingPlan');
    }

    private function pendingPlanChangeFromPayment(?AccessPayment $payment): ?array
    {
        $gatewayResponse = is_array($payment?->gateway_response) ? $payment->gateway_response : [];
        $subscription = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];
        return is_array($subscription['pending_plan_change'] ?? null) ? $subscription['pending_plan_change'] : null;
    }

    private function resolveSubscriptionPeriodEnd(Usuario $user, ?AccessPayment $payment = null): ?Carbon
    {
        $gatewayResponse = is_array($payment?->gateway_response) ? $payment->gateway_response : [];
        $snapshot = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];
        $value = $snapshot['current_period_end'] ?? $payment?->billing_period_end ?? $user->access_expires_at ?? null;
        return $value ? Carbon::parse($value)->endOfDay() : null;
    }

    private function serializePlanSummary(int $planId): ?array
    {
        $plan = $planId > 0 ? $this->billingPlanServicio->findById($planId) : null;
        if (! $plan) {
            return null;
        }

        return [
            'id' => $plan->id,
            'code' => $plan->code,
            'name' => $plan->name,
            'amount' => $this->billingPlanServicio->amountForPlan($plan),
            'currency' => $plan->currency ?: 'USD',
            'billing_cycle' => $this->billingPlanServicio->billingCycleForPlan($plan),
            'is_active' => (bool) $plan->is_active && (string) $plan->status === 'active',
        ];
    }

    private function timestampToDate(mixed $timestamp): ?string
    {
        return ! empty($timestamp)
            ? Carbon::createFromTimestamp((int) $timestamp)->toDateString()
            : null;
    }

    private function timestampToIso(mixed $timestamp): ?string
    {
        return ! empty($timestamp)
            ? Carbon::createFromTimestamp((int) $timestamp)->toIso8601String()
            : null;
    }

    private function resolveAccessPaymentPreview(): ?array
    {
        $plan = $this->billingPlanServicio->findActiveByCode(BillingPlanServicio::CLIENT_ACCESS_CODE);
        if (! $plan) {
            return null;
        }

        $baseAmount = $this->billingPlanServicio->amountForPlan($plan);
        if ($baseAmount <= 0) {
            return null;
        }

        $pricing = $this->paymentFeeCalculationServicio->membershipBreakdown($baseAmount);

        return [
            ...$pricing,
            'currency' => strtoupper((string) ($plan->currency ?: 'USD')),
            'billing_plan' => [
                'id' => $plan->id,
                'code' => $plan->code,
                'name' => $plan->name,
                'amount' => $plan->amount,
                'currency' => $plan->currency,
            ],
        ];
    }

    private function latestPaymentForUser(Usuario $user): ?AccessPayment
    {
        return AccessPayment::query()
            ->with('billingPlan:id,code,name,amount,currency')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();
    }

    private function paymentCanBeSyncedFromCheckout(AccessPayment $payment): bool
    {
        $sessionId = trim((string) $payment->provider_checkout_id);
        if ($sessionId === '' || ! config('services.stripe.secret')) {
            return false;
        }

        return in_array((string) $payment->status, [
            'pending',
            'processing',
            'requires_payment_method',
            'requires_confirmation',
            'requires_action',
            'payment_pending',
        ], true);
    }

    private function serializeAccessPayment(?AccessPayment $payment): ?array
    {
        if (! $payment) {
            return null;
        }

        $gatewayResponse = is_array($payment->gateway_response) ? $payment->gateway_response : [];
        $storedPricing = is_array($gatewayResponse['pricing'] ?? null) ? $gatewayResponse['pricing'] : [];
        $baseAmount = (float) ($storedPricing['base_amount'] ?? ($payment->billingPlan?->amount ?? $payment->billingPlan?->price ?? $payment->amount ?? 0));
        $stripeFee = (float) ($storedPricing['stripe_fee'] ?? max(round(((float) $payment->amount) - $baseAmount, 2), 0));
        $administrativeFee = (float) ($storedPricing['administrative_fee'] ?? 0);
        $totalAmount = (float) ($storedPricing['total_amount'] ?? ($payment->amount ?? ($baseAmount + $stripeFee + $administrativeFee)));

        return [
            'id' => $payment->id,
            'user_id' => $payment->user_id,
            'billing_plan_id' => $payment->billing_plan_id,
            'amount' => round((float) $payment->amount, 2),
            'base_amount' => round($baseAmount, 2),
            'stripe_fee' => round($stripeFee, 2),
            'administrative_fee' => round($administrativeFee, 2),
            'total_amount' => round($totalAmount, 2),
            'currency' => $payment->currency,
            'status' => $payment->status,
            'provider' => $payment->provider,
            'provider_payment_id' => $payment->provider_payment_id,
            'provider_invoice_id' => $payment->provider_invoice_id,
            'provider_subscription_id' => $payment->provider_subscription_id,
            'provider_customer_id' => $payment->provider_customer_id,
            'provider_checkout_id' => $payment->provider_checkout_id,
            'card_brand' => $payment->card_brand,
            'card_last4' => $payment->card_last4,
            'billing_period_start' => $payment->billing_period_start,
            'billing_period_end' => $payment->billing_period_end,
            'paid_at' => $payment->paid_at,
            'failure_reason' => $payment->failure_reason,
            'retry_count' => $payment->retry_count,
            'grace_period_ends_at' => $payment->grace_period_ends_at,
            'billing_plan' => $payment->billingPlan ? [
                'id' => $payment->billingPlan->id,
                'code' => $payment->billingPlan->code,
                'name' => $payment->billingPlan->name,
                'amount' => $payment->billingPlan->amount,
                'currency' => $payment->billingPlan->currency,
                'billing_cycle' => $this->billingPlanServicio->billingCycleForPlan($payment->billingPlan),
            ] : null,
            'gateway_response' => $gatewayResponse,
            'created_at' => $payment->created_at,
            'updated_at' => $payment->updated_at,
        ];
    }

    private function syncCheckoutSubscriptionStatus(AccessPayment $payment, string $sessionId): AccessPayment
    {
        $targetSessionId = trim($sessionId);
        if ($targetSessionId === '') {
            return $payment->fresh('billingPlan');
        }

        Stripe::setApiKey((string) config('services.stripe.secret'));
        $session = Session::retrieve($targetSessionId);
        abort_if(! $session, 404, 'Stripe no devolvio informacion de la sesion de Checkout.');

        $sessionMetadata = (array) ($session->metadata ?? []);
        $billingContext = (string) ($sessionMetadata['billing_context'] ?? '');
        if ($billingContext !== '' && $billingContext !== 'client_access_subscription') {
            abort(409, 'La sesion de Checkout no corresponde al acceso comercial recurrente.');
        }

        $subscriptionId = (string) ($session->subscription ?? '');
        $subscription = $subscriptionId !== '' ? StripeSubscription::retrieve($subscriptionId) : null;
        $invoicePayload = null;
        $invoiceId = (string) ($session->invoice ?? '');
        if ($invoiceId !== '') {
            $invoicePayload = Invoice::retrieve($invoiceId);
        }

        $subscriptionStatus = (string) ($subscription->status ?? '');
        $sessionStatus = (string) ($session->status ?? '');
        $sessionPaymentStatus = (string) ($session->payment_status ?? '');
        $invoiceStatus = (string) ($invoicePayload?->status ?? '');
        $invoicePaid = (bool) ($invoicePayload?->paid ?? false);
        $amountPaid = (int) ($invoicePayload?->amount_paid ?? 0);
        $isPaid = in_array($subscriptionStatus, ['active', 'trialing'], true)
            || $sessionPaymentStatus === 'paid'
            || $invoiceStatus === 'paid'
            || $invoicePaid
            || $amountPaid > 0;
        $accessStatus = $this->resolveCheckoutAccessStatus(
            sessionStatus: strtolower(trim($sessionStatus)),
            sessionPaymentStatus: strtolower(trim($sessionPaymentStatus)),
            subscriptionStatus: strtolower(trim($subscriptionStatus)),
            invoiceStatus: strtolower(trim($invoiceStatus)),
            isPaid: $isPaid,
        );
        $paymentStatus = $this->resolveCheckoutPaymentStatus(
            sessionStatus: strtolower(trim($sessionStatus)),
            sessionPaymentStatus: strtolower(trim($sessionPaymentStatus)),
            subscriptionStatus: strtolower(trim($subscriptionStatus)),
            invoiceStatus: strtolower(trim($invoiceStatus)),
            isPaid: $isPaid,
        );
        $periodStart = ! empty($subscription?->current_period_start)
            ? Carbon::createFromTimestamp((int) $subscription->current_period_start)->startOfDay()
            : ($payment->billing_period_start ? Carbon::parse($payment->billing_period_start)->startOfDay() : now()->startOfDay());
        $periodEnd = ! empty($subscription?->current_period_end)
            ? Carbon::createFromTimestamp((int) $subscription->current_period_end)->endOfDay()
            : ($payment->billing_period_end ? Carbon::parse($payment->billing_period_end)->endOfDay() : now()->addMonthNoOverflow()->endOfDay());

        $payload = [
            'pricing' => data_get($payment->gateway_response, 'pricing', []),
            'checkout_session' => json_decode(json_encode($session), true),
            'subscription' => $subscription ? json_decode(json_encode($subscription), true) : null,
            'invoice' => $invoicePayload ? json_decode(json_encode($invoicePayload), true) : null,
        ];

        DB::transaction(function () use ($payment, $session, $subscription, $invoicePayload, $isPaid, $paymentStatus, $accessStatus, $periodStart, $periodEnd, $payload) {
            $customerId = (string) ($session->customer ?? $subscription?->customer ?? $payment->provider_customer_id ?? '');
            $subscriptionId = (string) ($subscription?->id ?? $session->subscription ?? $payment->provider_subscription_id ?? '');
            $invoiceId = (string) ($invoicePayload?->id ?? $session->invoice ?? $payment->provider_invoice_id ?? '');
            $paymentIntentId = (string) ($invoicePayload?->payment_intent ?? $session->payment_intent ?? $payment->provider_payment_id ?? '');

            $payment->update([
                'status' => $paymentStatus,
                'provider_checkout_id' => (string) $session->id,
                'provider_customer_id' => $customerId !== '' ? $customerId : $payment->provider_customer_id,
                'provider_subscription_id' => $subscriptionId !== '' ? $subscriptionId : $payment->provider_subscription_id,
                'provider_invoice_id' => $invoiceId !== '' ? $invoiceId : $payment->provider_invoice_id,
                'provider_payment_id' => $paymentIntentId !== '' ? $paymentIntentId : $payment->provider_payment_id,
                'billing_period_start' => $periodStart->toDateString(),
                'billing_period_end' => $periodEnd->toDateString(),
                'paid_at' => $isPaid ? ($payment->paid_at ?: now()) : $payment->paid_at,
                'gateway_response' => $payload,
            ]);

            if ($isPaid) {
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
                        'access_expires_at' => $periodEnd,
                        'grace_period_ends_at' => null,
                        'next_retry_at' => null,
                        'provider_subscription_id' => $subscriptionId !== '' ? $subscriptionId : DB::raw('provider_subscription_id'),
                        'provider_customer_id' => $customerId !== '' ? $customerId : DB::raw('provider_customer_id'),
                        'access_payment_id' => $payment->id,
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('users')
                    ->where('id', $payment->user_id)
                    ->where(function ($query) use ($payment) {
                        $query->whereNull('access_payment_id')
                            ->orWhere('access_payment_id', '<=', $payment->id);
                    })
                    ->update([
                        'access_status' => $accessStatus,
                        'access_payment_id' => $payment->id,
                        'updated_at' => now(),
                    ]);
            }
        });

        return $payment->fresh('billingPlan');
    }

    private function checkoutCanBeReused(array $accessPayload): bool
    {
        $status = strtolower(trim((string) ($accessPayload['status'] ?? '')));

        return in_array($status, ['checkout_pending', 'payment_processing'], true);
    }

    private function resolveCheckoutAccessStatus(
        string $sessionStatus,
        string $sessionPaymentStatus,
        string $subscriptionStatus,
        string $invoiceStatus,
        bool $isPaid,
    ): string {
        if ($isPaid) {
            return 'active';
        }

        if ($sessionStatus === 'expired' || $subscriptionStatus === 'incomplete_expired') {
            return 'expired';
        }

        if (in_array($subscriptionStatus, ['canceled', 'cancelled'], true)) {
            return 'cancelled';
        }

        if (in_array($subscriptionStatus, ['past_due', 'unpaid'], true) || in_array($invoiceStatus, ['uncollectible', 'void'], true)) {
            return 'payment_failed';
        }

        if ($sessionStatus === 'open' || in_array($sessionPaymentStatus, ['unpaid', 'no_payment_required'], true)) {
            return 'checkout_pending';
        }

        return 'payment_processing';
    }

    private function resolveCheckoutPaymentStatus(
        string $sessionStatus,
        string $sessionPaymentStatus,
        string $subscriptionStatus,
        string $invoiceStatus,
        bool $isPaid,
    ): string {
        if ($isPaid) {
            return 'paid';
        }

        if ($sessionStatus === 'expired' || $subscriptionStatus === 'incomplete_expired') {
            return 'expired';
        }

        if (in_array($subscriptionStatus, ['canceled', 'cancelled'], true)) {
            return 'cancelled';
        }

        if (in_array($subscriptionStatus, ['past_due', 'unpaid'], true) || in_array($invoiceStatus, ['uncollectible', 'void'], true)) {
            return 'failed';
        }

        if ($sessionStatus === 'open' || in_array($sessionPaymentStatus, ['unpaid', 'no_payment_required'], true)) {
            return 'pending';
        }

        return 'processing';
    }

    private function resolveCancelledStatus(Usuario $user): string
    {
        if ($user->has_paid_access && in_array((string) $user->access_status, ['active', 'past_due', 'suspended', 'unpaid'], true)) {
            return (string) $user->access_status;
        }

        if (in_array((string) $user->access_status, ['payment_pending', 'checkout_pending', 'payment_processing', 'expired', 'payment_failed'], true)) {
            return 'cancelled';
        }

        $trialEndsAt = $user->trial_ends_at ? Carbon::parse($user->trial_ends_at) : null;
        $trialStillActive = ! $trialEndsAt || $trialEndsAt->isFuture();
        $freeQuoteLimit = max(1, (int) ($user->free_quote_limit ?? 1));
        $freeQuotesUsed = max(0, (int) ($user->free_quotes_used ?? 0));

        return $trialStillActive && $freeQuotesUsed < $freeQuoteLimit ? 'trial_active' : 'trial_used';
    }

    private function hasBlockingActiveAccess(Usuario $user): bool
    {
        $commercialAccess = $user->accessStatus()['commercial_access'] ?? [];
        $isActive = (bool) ($commercialAccess['access_is_active'] ?? false);
        $status = (string) ($commercialAccess['status'] ?? '');
        $expiresAtValue = $commercialAccess['access_expires_at'] ?? $user->access_expires_at;

        if (! $isActive || $status !== 'active' || ! $expiresAtValue) {
            return false;
        }

        $expiresAt = Carbon::parse($expiresAtValue);
        $renewalWindowStart = now()->copy()->addDays(7)->startOfDay();

        return $expiresAt->greaterThan($renewalWindowStart);
    }

    private function hasAnyActiveAccess(Usuario $user): bool
    {
        $commercialAccess = $user->accessStatus()['commercial_access'] ?? [];
        $isActive = (bool) ($commercialAccess['access_is_active'] ?? false);
        $isInGrace = (bool) ($commercialAccess['access_is_in_grace_period'] ?? false);
        $canReserve = (bool) data_get($commercialAccess, 'available_actions.can_reserve', false);

        return $isActive || ($isInGrace && $canReserve);
    }

    private function requiresBillingPortalManagement(Usuario $user): bool
    {
        $commercialAccess = $user->accessStatus()['commercial_access'] ?? [];

        return (bool) $user->provider_customer_id
            && (bool) data_get($commercialAccess, 'available_actions.should_manage_subscription', false);
    }
}
