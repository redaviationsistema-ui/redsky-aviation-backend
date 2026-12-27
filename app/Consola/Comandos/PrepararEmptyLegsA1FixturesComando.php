<?php

namespace App\Consola\Comandos;

use App\Enumeraciones\EmptyLegPaymentPurpose;
use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\Aeropuerto;
use App\Modelos\Aeronave;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegContractTemplate;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegBookingService;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentService;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegRefundService;
use App\Servicios\EmptyLegs\EmptyLegService;
use App\Servicios\Testing\A1PreparedFixtureGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PrepararEmptyLegsA1FixturesComando extends Command
{
    protected $signature = 'skygroup:empty-legs-a1-fixtures
        {action : dry-run, create, status o clean}
        {--batch= : UUID del lote para status o clean}
        {--execute : Confirmación explícita requerida para operaciones de escritura}';

    protected $description = 'Prepare and remove local-only synthetic Empty Legs A1 visual fixtures';

    private string $manifestDirectory;
    private array $manifest = [];

    public function handle(A1PreparedFixtureGuard $guard): int
    {
        try {
            $target = $guard->verify(in_array((string) $this->argument('action'), ['dry-run', 'create'], true));
            $this->manifestDirectory = sys_get_temp_dir().'/skygroup-empty-legs-a1-fixtures';
            $this->ensurePrivateDirectory();
            $action = (string) $this->argument('action');

            if ($action === 'dry-run') {
                $this->line('A1 target, ledger, schema and authorized baseline verified. No writes performed.');
                $this->line('Identity: '.$target['identity']);
                $this->line('Ledger: '.$target['ledger'].'; schema: '.$target['schema'].'; SHA-256: '.$target['rows']);

                return self::SUCCESS;
            }
            if (! in_array($action, ['create', 'status', 'clean'], true)) {
                throw new RuntimeException('Supported actions: dry-run, create, status, clean.');
            }
            $this->requireWriteAuthorization($action);

            return match ($action) {
                'create' => $this->createBatch($target),
                'status' => $this->showBatchStatus(),
                'clean' => $this->cleanBatch($guard),
            };
        } catch (Throwable $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }
    }

    private function requireWriteAuthorization(string $action): void
    {
        if ($action !== 'status' && (! $this->option('execute') || getenv('EMPTY_LEG_A1_FIXTURES') !== '1')) {
            throw new RuntimeException('Writes require --execute and EMPTY_LEG_A1_FIXTURES=1 in the process environment.');
        }
        if ($action === 'status' && $this->option('execute')) {
            throw new RuntimeException('Status is read-only; omit --execute.');
        }
    }

    private function createBatch(array $baseline): int
    {
        if ($this->option('batch')) {
            throw new RuntimeException('Create generates a new UUID; --batch is only for status and clean.');
        }
        if (! class_exists(\Tests\Support\FakeEmptyLegPaymentGateway::class)) {
            throw new RuntimeException('The local fake payment gateway is unavailable; no records were created.');
        }
        if (EmptyLegContractTemplate::query()->where('status', 'active')->exists()) {
            throw new RuntimeException('An active contract template exists outside this batch; refusing to alter template eligibility.');
        }

        $batch = (string) Str::uuid();
        $this->manifest = [
            'format' => 1, 'batch' => $batch, 'state' => 'creating', 'environment' => app()->environment(),
            'database_identity' => $baseline['identity'], 'baseline' => $baseline,
            'history_note' => 'La diferencia histórica no pudo determinarse. Esta línea base no certifica la conservación de datos anteriores a su establecimiento.',
            'created_at' => now('UTC')->toISOString(),
            'accounts' => [], 'provider_ids' => [], 'airport_ids' => [], 'aircraft_ids' => [],
            'empty_leg_ids' => [], 'publication_ids' => [], 'booking_ids' => [], 'payment_attempt_ids' => [],
            'refund_ids' => [], 'template_ids' => [], 'contract_ids' => [], 'document_ids' => [], 'outbox_events' => [],
            'document_paths' => [], 'scenario_ids' => [],
        ];
        $this->saveManifest();

        try {
            DB::transaction(function (): void {
                $this->createFixtures();
            }, 3);
            $this->manifest['state'] = 'ready';
            $this->manifest['ready_at'] = now('UTC')->toISOString();
            $this->manifest['post_create_fingerprint'] = app(A1PreparedFixtureGuard::class)->rowsFingerprint();
            $this->saveManifest();
            $this->info('A1 synthetic fixture batch created. Credentials are stored only in the private manifest.');
            $this->line('Batch: '.$batch);
            $this->line('Private manifest: '.$this->manifestPath($batch));
            $this->line('Scenario IDs: '.json_encode($this->manifest['scenario_ids'], JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $failure) {
            $this->manifest['state'] = 'partial';
            $this->manifest['failure_class'] = class_basename($failure);
            $this->manifest['failure_message'] = Str::limit($failure->getMessage(), 300, '');
            $this->saveManifest();
            $this->error('Batch creation stopped. Partial IDs and safe-cleanup data are in its private manifest.');
            $this->line('Batch: '.$batch);
            try {
                $this->cleanBatch(app(A1PreparedFixtureGuard::class), $batch);
            } catch (Throwable $cleanupFailure) {
                $this->error('Automatic batch-only cleanup could not be verified: '.$cleanupFailure->getMessage());
                $this->line('Do not retry creation. Inspect the private manifest and resolve the exact batch first.');
            }

            return self::FAILURE;
        }
    }

    private function createFixtures(): void
    {
        config([
            'empty_legs.bookings_enabled' => true,
            'empty_legs.payments_enabled' => true,
            'empty_legs.live_payments_enabled' => false,
            'empty_legs.balance_due_days' => 30,
            'services.stripe.secret' => 'sk_test_a1fixtureonly',
            'services.stripe.publishable' => 'pk_test_a1fixtureonly',
            'services.stripe.webhook_secret' => 'whsec_a1fixtureonly',
        ]);
        $gateway = new \Tests\Support\FakeEmptyLegPaymentGateway;
        app()->instance(EmptyLegPaymentGateway::class, $gateway);

        $password = Str::random(48);
        $roles = [
            'contract_admin' => ['role' => 'admin', 'label' => 'Administrador sintético'],
            'template_approver' => ['role' => 'admin', 'label' => 'Aprobador sintético'],
            'provider_a' => ['role' => 'provider', 'label' => 'Proveedor sintético A'],
            'provider_b' => ['role' => 'provider', 'label' => 'Proveedor sintético B'],
            'client_a' => ['role' => 'client', 'label' => 'Cliente sintético A'],
            'client_b' => ['role' => 'client', 'label' => 'Cliente sintético B'],
        ];
        foreach ($roles as $key => $spec) {
            $user = Usuario::factory()->create([
                'name' => 'A1 Fixture '.$spec['label'].' '.substr($this->manifest['batch'], 0, 8),
                'email' => 'a1.'.str_replace('_', '.', $key).'.'.str_replace('-', '', $this->manifest['batch']).'@example.test',
                'password' => Hash::make($password), 'role' => $spec['role'], 'status' => 'active',
                'email_verified_at' => now('UTC'),
            ]);
            $this->manifest['accounts'][$key] = [
                'user_id' => (int) $user->id, 'role' => $spec['role'], 'email' => $user->email, 'password' => $password,
            ];
            $this->saveManifest();
        }

        foreach (['a', 'b'] as $key) {
            $user = Usuario::query()->findOrFail($this->manifest['accounts']['provider_'.$key]['user_id']);
            $provider = Proveedor::query()->create([
                'user_id' => $user->id,
                'company_name' => 'A1 Synthetic Provider '.strtoupper($key).' '.$this->manifest['batch'],
                'commercial_name' => 'A1 Synthetic '.strtoupper($key), 'company_email' => $user->email,
                'base_airport' => 'Q'.strtoupper($key).'A1', 'status' => 'active', 'operator_status' => 'active',
                'approval_status' => 'approved', 'admin_validation_status' => 'approved', 'access_enabled' => true,
            ]);
            $user->forceFill(['provider_id' => $provider->id])->save();
            $this->manifest['provider_ids'][] = (int) $provider->id;
            $this->manifest['accounts']['provider_'.$key]['provider_id'] = (int) $provider->id;
            $this->saveManifest();
        }

        $airports = [];
        foreach ([['a', 19.4361, -99.0719], ['b', 20.5218, -103.3112], ['c', 21.0365, -86.8771], ['d', 25.7933, -80.2906]] as [$key, $lat, $lng]) {
            $airport = $this->createAirport($key, $lat, $lng);
            $airports[$key] = $airport;
            $this->manifest['airport_ids'][] = (int) $airport->id;
            $this->saveManifest();
        }

        $providers = [];
        foreach (['a', 'b'] as $key) {
            $providerId = (int) $this->manifest['accounts']['provider_'.$key]['provider_id'];
            $providers[$key] = Proveedor::query()->findOrFail($providerId);
        }
        $scenarioNames = ['deposit_balance', 'paid_without_template', 'paid_with_contract', 'partial_refund', 'full_refund', 'payment_failed', 'financial_review', 'cancelled'];
        $legs = [];
        foreach ($scenarioNames as $index => $scenario) {
            $owner = $index % 2 === 0 ? 'a' : 'b';
            $aircraft = Aeronave::factory()->create([
                'provider_id' => $providers[$owner]->id, 'capacity' => 8, 'range_km' => 5000,
                'registration' => 'XA-A1'.Str::upper(Str::random(7)), 'base_airport_id' => $airports[$owner === 'a' ? 'a' : 'c']->id,
                'base_airport' => $airports[$owner === 'a' ? 'a' : 'c']->icao, 'approved_at' => now('UTC'), 'status' => 'active',
            ]);
            $this->manifest['aircraft_ids'][] = (int) $aircraft->id;
            $this->saveManifest();
            $from = $owner === 'a' ? $airports['a'] : $airports['c'];
            $to = $owner === 'a' ? $airports['b'] : $airports['d'];
            $departure = CarbonImmutable::now('UTC')->addDays(10 + $index)->setTime(16, 0);
            $depositPercent = in_array($scenario, ['paid_without_template', 'paid_with_contract', 'partial_refund', 'full_refund'], true) ? 100 : 50;
            $leg = app(EmptyLegService::class)->save((int) $providers[$owner]->id, null, [
                'aircraft_id' => $aircraft->id, 'origin_airport_id' => $from->id, 'destination_airport_id' => $to->id,
                'departure_at' => $departure->toISOString(), 'arrival_at' => $departure->addHours(2)->toISOString(),
                'booking_deadline_at' => $departure->subDay()->toISOString(), 'offered_seats' => 8,
                'price_per_seat_minor' => 245000, 'currency' => $index === 7 ? 'USD' : 'MXN', 'deposit_percent' => $depositPercent,
            ]);
            $leg = app(EmptyLegService::class)->transition((int) $providers[$owner]->id, (int) $leg->id, EmptyLegPublicationStatus::Published, 'Publicación sintética A1');
            $this->manifest['empty_leg_ids'][] = (int) $leg->id;
            $this->manifest['publication_ids'][] = (int) $leg->publication->id;
            $legs[$scenario] = $leg;
            $this->saveManifest();
        }

        $clients = [
            (int) $this->manifest['accounts']['client_a']['user_id'],
            (int) $this->manifest['accounts']['client_b']['user_id'],
        ];
        $bookings = [];
        foreach ($scenarioNames as $index => $scenario) {
            $clientId = $clients[$index % 2];
            $created = app(EmptyLegBookingService::class)->create($clientId, (int) $legs[$scenario]->id, 1);
            $booking = $created['booking'];
            $booking = app(EmptyLegBookingService::class)->replacePassengers($clientId, (int) $booking->id, [['full_name' => 'Pasajero Sintético '.($index + 1)]]);
            $bookings[$scenario] = $booking;
            $this->manifest['booking_ids'][] = (int) $booking->id;
            $this->manifest['scenario_ids'][$scenario] = ['booking_id' => (int) $booking->id, 'empty_leg_id' => (int) $legs[$scenario]->id, 'provider_id' => (int) $legs[$scenario]->provider_id, 'client_id' => $clientId];
            $this->saveManifest();
        }

        $this->settle($bookings['deposit_balance'], $clients[0], $gateway, EmptyLegPaymentPurpose::Deposit, false);
        $this->settle($bookings['paid_without_template'], $clients[1], $gateway, EmptyLegPaymentPurpose::Full, true);
        $paidWithoutTemplate = $bookings['paid_without_template']->fresh()->load('paymentAttempts');
        $this->manifest['scenario_ids']['paid_without_template']['settlement_diagnostics'] = [
            'booking_financial_status' => $paidWithoutTemplate->financial_status?->value,
            'total_minor' => (int) $paidWithoutTemplate->total_minor,
            'paid_minor' => (int) $paidWithoutTemplate->paid_minor,
            'balance_minor' => (int) $paidWithoutTemplate->balance_minor,
            'attempts' => $paidWithoutTemplate->paymentAttempts->map(fn ($attempt) => [
                'status' => $attempt->status?->value, 'purpose' => $attempt->purpose?->value,
                'amount_requested_minor' => (int) $attempt->amount_requested_minor,
                'amount_received_minor' => (int) $attempt->amount_received_minor,
                'currency' => $attempt->currency, 'amount_received_currency' => $attempt->amount_received_currency,
            ])->all(),
        ];
        $this->saveManifest();
        $this->manifest['scenario_ids']['paid_without_template']['contract_state_without_active_template'] = app(EmptyLegContractService::class)->state($paidWithoutTemplate);
        $this->saveManifest();

        $registry = app(EmptyLegContractTemplateRegistry::class);
        $draft = $registry->createDraft($this->templateData('a1-draft-'.$this->shortBatch()), (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $this->manifest['template_ids'][] = (int) $draft->id;
        $this->manifest['scenario_ids']['template_draft_id'] = (int) $draft->id;
        $this->saveManifest();
        $pending = $registry->createDraft($this->templateData('a1-pending-'.$this->shortBatch()), (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $this->manifest['template_ids'][] = (int) $pending->id;
        $pending = $registry->submit($pending, (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $this->manifest['scenario_ids']['template_pending_id'] = (int) $pending->id;
        $this->saveManifest();
        $active = $registry->createDraft($this->templateData('a1-active-'.$this->shortBatch()), (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $this->manifest['template_ids'][] = (int) $active->id;
        $active = $registry->submit($active, (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $active = $registry->approve($active, (int) $this->manifest['accounts']['template_approver']['user_id'], 'A1-SYNTHETIC-'.$this->shortBatch());
        $active = $registry->activate($active, 'test');
        $this->manifest['scenario_ids']['template_active_id'] = (int) $active->id;
        $this->saveManifest();
        $retired = $registry->createDraft($this->templateData('a1-retired-'.$this->shortBatch()), (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $this->manifest['template_ids'][] = (int) $retired->id;
        $retired = $registry->submit($retired, (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $retired = $registry->approve($retired, (int) $this->manifest['accounts']['template_approver']['user_id'], 'A1-RETIRED-'.$this->shortBatch());
        $registry->retire($retired);
        $this->manifest['scenario_ids']['template_retired_id'] = (int) $retired->id;
        $this->saveManifest();

        $this->settle($bookings['paid_with_contract'], $clients[0], $gateway, EmptyLegPaymentPurpose::Full, true);
        $contractResult = app(EmptyLegContractService::class)->requestGeneration(
            (int) $bookings['paid_with_contract']->id, $clients[0], $clients[0], 'a1-fixture-'.$this->shortBatch(),
        );
        if (! in_array((int) $contractResult['status_code'], [200, 201], true)) {
            throw new RuntimeException('Contract fixture generation was blocked: '.json_encode($contractResult['state']['reasons'] ?? []));
        }
        $bookings['paid_with_contract']->refresh()->load('contract.documents');
        $contract = $bookings['paid_with_contract']->contract;
        $document = $contract?->documents->first();
        if (! $contract || ! $document || ! app(EmptyLegContractService::class)->state($bookings['paid_with_contract'])['document_available']) {
            throw new RuntimeException('Contract fixture did not produce an integrity-verified private PDF.');
        }
        $this->manifest['contract_ids'][] = (int) $contract->id;
        $this->manifest['document_ids'][] = (int) $document->id;
        $this->manifest['document_paths'][] = (string) $document->pdf_private_path;
        $this->manifest['scenario_ids']['paid_with_contract']['contract_id'] = (int) $contract->id;
        $this->manifest['scenario_ids']['paid_with_contract']['document_id'] = (int) $document->id;
        $this->manifest['scenario_ids']['paid_with_contract']['pdf_sha256'] = $document->pdf_sha256;
        $this->saveManifest();

        $this->settle($bookings['partial_refund'], $clients[1], $gateway, EmptyLegPaymentPurpose::Full, true);
        $this->refund($bookings['partial_refund'], 50000, (int) $this->manifest['accounts']['contract_admin']['user_id']);
        $this->settle($bookings['full_refund'], $clients[0], $gateway, EmptyLegPaymentPurpose::Full, true);
        $this->refund($bookings['full_refund'], (int) $bookings['full_refund']->total_minor, (int) $this->manifest['accounts']['contract_admin']['user_id']);

        $this->failPayment($bookings['payment_failed'], $clients[1], $gateway);
        $this->reviewPayment($bookings['financial_review'], $clients[0], $gateway);
        app(EmptyLegBookingService::class)->cancel($clients[1], (int) $bookings['cancelled']->id, 'Cancelación sintética de prueba');
        $this->manifest['scenario_ids']['cancelled']['status'] = EmptyLegBooking::query()->findOrFail($bookings['cancelled']->id)->status->value;
        $this->registerBatchOutboxEvents();
        $this->saveManifest();
    }

    private function settle(EmptyLegBooking $booking, int $clientId, object $gateway, EmptyLegPaymentPurpose $purpose, bool $full): void
    {
        $result = app(EmptyLegPaymentService::class)->createIntent($clientId, (int) $booking->id, $purpose, 'a1-fixture-'.$this->shortBatch().'-'.Str::random(10));
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $result['id'] ?? data_get($result, 'payment.id'))->first();
        $attempt ??= EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->latest('id')->firstOrFail();
        $this->manifest['payment_attempt_ids'][] = (int) $attempt->id;
        $intent = $gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        $intent->status = 'succeeded';
        $intent->amount_received = (int) $attempt->amount_requested_minor;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_a1_fixture_'.Str::lower(Str::random(20)), now('UTC')->timestamp, 'a1_fake_gateway');
        $this->saveManifest();

        if ($full && $booking->fresh()->financial_status?->value !== 'paid') {
            $balance = app(EmptyLegPaymentService::class)->createIntent($clientId, (int) $booking->id, EmptyLegPaymentPurpose::Balance, 'a1-fixture-balance-'.$this->shortBatch().'-'.Str::random(10));
            $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->latest('id')->firstOrFail();
            $this->manifest['payment_attempt_ids'][] = (int) $attempt->id;
            $intent = $gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
            $intent->status = 'succeeded';
            $intent->amount_received = (int) $attempt->amount_requested_minor;
            app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_a1_fixture_'.Str::lower(Str::random(20)), now('UTC')->timestamp, 'a1_fake_gateway');
            $this->saveManifest();
        }
        $this->manifest['scenario_ids'][$this->scenarioForBooking((int) $booking->id)]['financial_status'] = $booking->fresh()->financial_status->value;
        $this->saveManifest();
    }

    private function failPayment(EmptyLegBooking $booking, int $clientId, object $gateway): void
    {
        try {
            app(EmptyLegPaymentService::class)->createIntent($clientId, (int) $booking->id, EmptyLegPaymentPurpose::Full, 'a1-fixture-failed-'.$this->shortBatch());
        } catch (HttpResponseException $exception) {
            if ($exception->getResponse()->getStatusCode() !== 503) throw $exception;
        }
        $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->latest('id')->firstOrFail();
        $this->manifest['payment_attempt_ids'][] = (int) $attempt->id;
        $intent = $gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        $intent->status = 'requires_payment_method';
        $intent->last_payment_error = (object) ['code' => 'card_declined'];
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.payment_failed', 'evt_a1_fixture_'.Str::lower(Str::random(20)), now('UTC')->timestamp, 'a1_fake_gateway');
        $this->manifest['scenario_ids']['payment_failed']['financial_status'] = $booking->fresh()->financial_status->value;
        $this->saveManifest();
    }

    private function reviewPayment(EmptyLegBooking $booking, int $clientId, object $gateway): void
    {
        $gateway->timeoutAfterCreate = true;
        try {
            app(EmptyLegPaymentService::class)->createIntent($clientId, (int) $booking->id, EmptyLegPaymentPurpose::Full, 'a1-fixture-review-'.$this->shortBatch());
        } catch (HttpResponseException $exception) {
            if (! in_array($exception->getResponse()->getStatusCode(), [502, 503], true)) throw $exception;
        }
        $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->latest('id')->firstOrFail();
        $this->manifest['payment_attempt_ids'][] = (int) $attempt->id;
        // Advance the process clock for this scenario instead of rewriting the
        // attempt timestamp; this avoids DB/application timezone conversion.
        $gateway->intents = [];
        $gateway->intentKeys = [];
        Carbon::setTestNow(now('UTC')->addHours(25));
        try {
            app(EmptyLegPaymentService::class)->reconcile($clientId, (int) $booking->id, (string) $attempt->uuid);
        } catch (HttpResponseException $exception) {
            if ($exception->getResponse()->getStatusCode() !== 409) throw $exception;
        } finally {
            Carbon::setTestNow();
        }
        $booking->refresh();
        if ($booking->financial_status?->value !== 'review_required'
            || ! $booking->financialExceptions()->where('payment_attempt_id', $attempt->id)->where('status', 'open')->exists()) {
            $attempt->refresh();
            throw new RuntimeException('The reconciliation service did not produce the authorized review_required scenario (booking='
                .$booking->financial_status?->value.', attempt='.$attempt->status?->value.', age_hours='
                .($attempt->created_at?->diffInHours(now('UTC')) ?? -1).', intent_attached='.($attempt->stripe_payment_intent_id ? 'yes' : 'no')
                .', open_exception='.($booking->financialExceptions()->where('payment_attempt_id', $attempt->id)->where('status', 'open')->exists() ? 'yes' : 'no').').');
        }
        $this->manifest['scenario_ids']['financial_review']['financial_status'] = $booking->fresh()->financial_status->value;
        $this->manifest['scenario_ids']['financial_review']['exception_id'] = (int) $booking->financialExceptions()->where('payment_attempt_id', $attempt->id)->value('id');
        $this->saveManifest();
    }

    private function refund(EmptyLegBooking $booking, int $amount, int $adminId): void
    {
        $attempt = $booking->paymentAttempts()->where('status', 'succeeded')->latest('id')->firstOrFail();
        $refund = EmptyLegRefund::query()->create([
            'uuid' => (string) Str::uuid(), 'payment_attempt_id' => $attempt->id, 'booking_id' => $booking->id,
            'amount_minor' => $amount, 'currency' => $booking->currency, 'status' => 'pending',
            'reason' => 'admin_requested', 'reason_details' => 'Prueba sintética A1 '.$this->shortBatch(),
            'request_idempotency_hash' => hash('sha256', 'a1-fixture-refund:'.$this->manifest['batch'].':'.$booking->id),
            'stripe_idempotency_key' => 'a1-fixture-refund:'.Str::uuid(),
            'requested_at' => now('UTC'), 'requested_by_user_id' => $adminId,
        ]);
        $this->manifest['refund_ids'][] = (int) $refund->id;
        app(EmptyLegRefundService::class)->process((int) $refund->id);
        $refund->refresh();
        if ($refund->status->value !== 'succeeded') throw new RuntimeException('Fake refund did not reach succeeded through the refund processor.');
        $scenario = $this->scenarioForBooking((int) $booking->id);
        $this->manifest['scenario_ids'][$scenario]['refund_id'] = (int) $refund->id;
        $this->manifest['scenario_ids'][$scenario]['financial_status'] = $booking->fresh()->financial_status->value;
        $this->saveManifest();
    }

    private function scenarioForBooking(int $bookingId): string
    {
        foreach ($this->manifest['scenario_ids'] as $key => $scenario) {
            if (is_array($scenario) && (int) ($scenario['booking_id'] ?? 0) === $bookingId) return $key;
        }

        throw new RuntimeException('Fixture scenario not recorded for booking '.$bookingId.'.');
    }

    private function createAirport(string $key, float $lat, float $lng): Aeropuerto
    {
        $icao = 'Q'.Str::upper(Str::random(3));
        while (Aeropuerto::query()->where('icao', $icao)->exists()) $icao = 'Q'.Str::upper(Str::random(3));
        $iata = 'Z'.Str::upper(Str::random(2));
        while (Aeropuerto::query()->where('iata', $iata)->exists()) $iata = 'Z'.Str::upper(Str::random(2));

        return Aeropuerto::query()->create([
            'icao' => $icao, 'iata' => $iata, 'name' => 'A1 Synthetic Airport '.strtoupper($key),
            'city' => 'A1 Synthetic City '.strtoupper($key), 'country' => 'México', 'latitude' => $lat, 'longitude' => $lng,
            'timezone' => 'America/Mexico_City', 'status' => 'active',
        ]);
    }

    private function templateData(string $version): array
    {
        return [
            'version' => $version,
            'company_snapshot' => ['legal_name' => 'Proveedor Sintético A1, S.A. de C.V.', 'identification' => 'RFC-A1-SYNTHETIC', 'contact' => 'a1-contract@example.test', 'signer_name' => 'Representante Sintético'],
            'legal_sections' => [['title' => 'Contenido sintético de validación', 'body' => 'Este texto es exclusivamente de prueba local A1 y no constituye un contrato ni asesoría jurídica.']],
        ];
    }

    private function cleanBatch(A1PreparedFixtureGuard $guard, ?string $batchId = null): int
    {
        $batch = $batchId ?? (string) $this->option('batch');
        $this->loadManifest($batch);
        if (! in_array($this->manifest['state'] ?? '', ['ready', 'partial', 'creating', 'cleanup_pending', 'integrity_failed', 'cleaned'], true)) throw new RuntimeException('Manifest state is not cleanable.');
        if (! hash_equals((string) ($this->manifest['database_identity'] ?? ''), A1PreparedFixtureGuard::identity())) throw new RuntimeException('Manifest target does not match A1.');
        try {
            $this->assertBatchOwnership();
            $this->registerBatchOutboxEvents();
            $this->assertPrivateDocumentPaths();
        } catch (Throwable $failure) {
            $this->manifest['state'] = 'integrity_failed';
            $this->manifest['cleanup_failure'] = ['class' => class_basename($failure), 'message' => Str::limit($failure->getMessage(), 300, '')];
            $this->saveManifest();
            throw $failure;
        }

        $this->manifest['state'] = 'cleanup_pending';
        $this->manifest['cleanup_attempts'] = (int) ($this->manifest['cleanup_attempts'] ?? 0) + 1;
        $this->manifest['cleanup_started_at'] = now('UTC')->toISOString();
        $this->manifest['cleanup_failure'] = null;
        $this->saveManifest();
        try {
            DB::transaction(function (): void {
            $users = $this->ids($this->manifest['accounts'] ?? [], 'user_id');
            $bookings = $this->manifest['booking_ids'] ?? [];
            $legs = $this->manifest['empty_leg_ids'] ?? [];
            $contracts = $this->manifest['contract_ids'] ?? [];
            $attempts = $this->manifest['payment_attempt_ids'] ?? [];

            DB::table('api_tokens')->whereIn('user_id', $users)->delete();
            if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                DB::table('sessions')->whereIn('user_id', $users)->delete();
            }
            DB::table('audit_logs')->whereIn('user_id', $users)->delete();
            DB::table('audit_logs')->whereIn('admin_user_id', $users)->delete();
            if ($contracts) DB::table('empty_leg_contract_events')->whereIn('contract_id', $contracts)->delete();
            if ($bookings) DB::table('empty_leg_contract_events')->whereIn('empty_leg_booking_id', $bookings)->delete();
            if ($contracts) DB::table('empty_leg_contract_documents')->whereIn('contract_id', $contracts)->delete();
            if ($bookings) DB::table('empty_leg_contracts')->whereIn('empty_leg_booking_id', $bookings)->delete();
            if ($attempts) DB::table('empty_leg_payment_reconciliations')->whereIn('payment_attempt_id', $attempts)->delete();
            if ($bookings) DB::table('empty_leg_financial_audits')->whereIn('booking_id', $bookings)->delete();
            if ($attempts) DB::table('empty_leg_financial_audits')->whereIn('payment_attempt_id', $attempts)->delete();
            if ($bookings) DB::table('empty_leg_financial_exceptions')->whereIn('booking_id', $bookings)->delete();
            if ($attempts) DB::table('empty_leg_refunds')->whereIn('payment_attempt_id', $attempts)->delete();
            if ($bookings) DB::table('empty_leg_passengers')->whereIn('booking_id', $bookings)->delete();
            if ($bookings) DB::table('empty_leg_payment_attempts')->whereIn('booking_id', $bookings)->delete();
            if ($bookings) DB::table('empty_leg_bookings')->whereIn('id', $bookings)->delete();
            $legIds = $this->manifest['empty_leg_ids'] ?? [];
            if ($legIds) DB::table('aircraft_availability_blocks')->whereIn('empty_leg_id', $legIds)->delete();
            if ($legs) DB::table('empty_leg_publications')->whereIn('empty_leg_id', $legs)->delete();
            if ($legs) DB::table('empty_legs')->whereIn('id', $legs)->delete();
            $outboxEvents = $this->manifest['outbox_events'] ?? [];
            $outboxUuids = array_values(array_unique(array_column($outboxEvents, 'event_uuid')));
            if ($outboxUuids) {
                $existingEvents = DB::table('empty_leg_event_outbox')->whereIn('event_uuid', $outboxUuids)->get(['event_uuid', 'event_type', 'aggregate_type', 'aggregate_id']);
                $expectedByUuid = collect($outboxEvents)->keyBy('event_uuid');
                foreach ($existingEvents as $event) {
                    $expected = $expectedByUuid->get((string) $event->event_uuid);
                    if (!$expected || $expected['event_type'] !== $event->event_type
                        || $expected['aggregate_type'] !== $event->aggregate_type
                        || (int) $expected['aggregate_id'] !== (int) $event->aggregate_id) {
                        throw new RuntimeException('Outbox event does not exactly match the recorded batch manifest.');
                    }
                }
                $deliveriesExpected = DB::table('empty_leg_notification_deliveries')->whereIn('event_uuid', $existingEvents->pluck('event_uuid')->all())->count();
                $deliveriesDeleted = DB::table('empty_leg_notification_deliveries')->whereIn('event_uuid', $existingEvents->pluck('event_uuid')->all())->delete();
                if ($deliveriesDeleted !== $deliveriesExpected) throw new RuntimeException('Notification delivery count changed during batch cleanup.');
                $outboxExpected = $existingEvents->count();
                $outboxDeleted = DB::table('empty_leg_event_outbox')->whereIn('event_uuid', $existingEvents->pluck('event_uuid')->all())->delete();
                if ($outboxDeleted !== $outboxExpected) throw new RuntimeException('Outbox event count changed during batch cleanup.');
            }
            if (! empty($this->manifest['template_ids'])) DB::table('empty_leg_contract_templates')->whereIn('id', $this->manifest['template_ids'])->delete();
            if (! empty($this->manifest['aircraft_ids'])) DB::table('aircraft')->whereIn('id', $this->manifest['aircraft_ids'])->delete();
            if (! empty($this->manifest['provider_ids'])) DB::table('providers')->whereIn('id', $this->manifest['provider_ids'])->delete();
            if ($users) DB::table('users')->whereIn('id', $users)->delete();
            if (! empty($this->manifest['airport_ids'])) DB::table('airports')->whereIn('id', $this->manifest['airport_ids'])->delete();
            }, 3);
        } catch (Throwable $failure) {
            $this->manifest['state'] = 'cleanup_pending';
            $this->manifest['cleanup_failure'] = ['class' => class_basename($failure), 'message' => Str::limit($failure->getMessage(), 300, '')];
            $this->saveManifest();
            throw $failure;
        }

        try {
            foreach ($this->manifest['document_paths'] ?? [] as $path) {
                if (! is_string($path) || str_contains($path, '..') || str_starts_with($path, '/')) throw new RuntimeException('Unsafe private PDF path in manifest; database rows removed, file cleanup stopped.');
                if (Storage::disk('charter_private')->exists($path)
                    && (! Storage::disk('charter_private')->delete($path) || Storage::disk('charter_private')->exists($path))) {
                    throw new RuntimeException('Private document deletion could not be verified.');
                }
            }
            $residuals = $this->findBatchResiduals();
            $guarded = $guard->verify(false);
        } catch (Throwable $failure) {
            $this->manifest['state'] = 'cleanup_pending';
            $this->manifest['cleanup_failure'] = ['class' => class_basename($failure), 'message' => Str::limit($failure->getMessage(), 300, '')];
            $this->saveManifest();
            throw $failure;
        }
        $this->manifest['post_cleanup_fingerprint'] = $guarded['rows'];
        if ($residuals !== []) {
            $this->manifest['state'] = 'cleanup_pending';
            $this->manifest['cleanup_failure'] = ['class' => 'ResidualBatchRows', 'message' => json_encode($residuals, JSON_UNESCAPED_SLASHES)];
            $this->saveManifest();
            $this->error('Batch cleanup remains incomplete; no additional rows were deleted.');
            return self::FAILURE;
        }
        if (! hash_equals(A1PreparedFixtureGuard::BASELINE_ROWS, $guarded['rows'])) {
            $this->manifest['state'] = 'integrity_failed';
            $this->manifest['cleanup_failure'] = ['class' => 'BaselineFingerprintMismatch', 'message' => 'No residual manifest rows were found, but the authorized baseline fingerprint differs.'];
            $this->saveManifest();
            $this->error('Post-clean fingerprint differs from the authorized baseline; no further deletion was attempted.');
            return self::FAILURE;
        }
        $this->manifest['state'] = 'cleaned';
        $this->manifest['cleaned_at'] = now('UTC')->toISOString();
        $this->manifest['cleanup_failure'] = null;
        $this->saveManifest();
        $this->line('Cleaned only manifest-listed records; current fingerprint: '.$guarded['rows']);

        return self::SUCCESS;
    }

    private function registerBatchOutboxEvents(): void
    {
        $scopes = [
            'booking' => $this->manifest['booking_ids'] ?? [],
            'empty_leg' => $this->manifest['empty_leg_ids'] ?? [],
            'publication' => $this->manifest['publication_ids'] ?? [],
        ];
        $rows = collect();
        foreach ($scopes as $type => $ids) {
            if (!$ids) continue;
            $rows = $rows->concat(DB::table('empty_leg_event_outbox')->where('aggregate_type', $type)->whereIn('aggregate_id', $ids)->get(['event_uuid', 'event_type', 'aggregate_type', 'aggregate_id']));
        }
        $events = $rows->unique('event_uuid')->map(fn ($row) => [
            'event_uuid' => (string) $row->event_uuid,
            'event_type' => (string) $row->event_type,
            'aggregate_type' => (string) $row->aggregate_type,
            'aggregate_id' => (int) $row->aggregate_id,
        ])->values()->all();
        foreach ($events as $event) {
            if (! str_starts_with($event['event_type'], 'empty_legs.') || ! in_array($event['aggregate_id'], $scopes[$event['aggregate_type']] ?? [], true)) {
                throw new RuntimeException('An outbox event in a batch scope has an unexpected event type or aggregate.');
            }
        }
        $this->manifest['outbox_events'] = $events;
        $this->manifest['outbox_event_uuids'] = array_column($events, 'event_uuid');
        $this->manifest['outbox_events_recorded_at'] = now('UTC')->toISOString();
        $this->saveManifest();
    }

    private function findBatchResiduals(): array
    {
        $residuals = [];
        $idTables = [
            'users' => $this->ids($this->manifest['accounts'] ?? [], 'user_id'),
            'providers' => $this->manifest['provider_ids'] ?? [],
            'airports' => $this->manifest['airport_ids'] ?? [],
            'aircraft' => $this->manifest['aircraft_ids'] ?? [],
            'empty_legs' => $this->manifest['empty_leg_ids'] ?? [],
            'empty_leg_publications' => $this->manifest['publication_ids'] ?? [],
            'empty_leg_bookings' => $this->manifest['booking_ids'] ?? [],
            'empty_leg_payment_attempts' => $this->manifest['payment_attempt_ids'] ?? [],
            'empty_leg_refunds' => $this->manifest['refund_ids'] ?? [],
            'empty_leg_contract_templates' => $this->manifest['template_ids'] ?? [],
            'empty_leg_contracts' => $this->manifest['contract_ids'] ?? [],
            'empty_leg_contract_documents' => $this->manifest['document_ids'] ?? [],
        ];
        foreach ($idTables as $table => $ids) if ($ids && DB::table($table)->whereIn('id', $ids)->exists()) $residuals[$table] = true;
        $users = $idTables['users'];
        if ($users && DB::table('api_tokens')->whereIn('user_id', $users)->exists()) $residuals['api_tokens'] = true;
        if ($users && Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id') && DB::table('sessions')->whereIn('user_id', $users)->exists()) $residuals['sessions'] = true;
        if ($users && (DB::table('audit_logs')->whereIn('user_id', $users)->exists() || DB::table('audit_logs')->whereIn('admin_user_id', $users)->exists())) $residuals['audit_logs'] = true;
        $eventUuids = $this->manifest['outbox_event_uuids'] ?? [];
        if ($eventUuids && DB::table('empty_leg_event_outbox')->whereIn('event_uuid', $eventUuids)->exists()) $residuals['empty_leg_event_outbox'] = true;
        if ($eventUuids && DB::table('empty_leg_notification_deliveries')->whereIn('event_uuid', $eventUuids)->exists()) $residuals['empty_leg_notification_deliveries'] = true;
        foreach ($this->manifest['document_paths'] ?? [] as $path) if (Storage::disk('charter_private')->exists($path)) $residuals['private_documents'] = true;

        return $residuals;
    }

    private function assertBatchOwnership(): void
    {
        $batch = (string) ($this->manifest['batch'] ?? '');
        $token = str_replace('-', '', $batch);
        if (! Str::isUuid($batch) || ($this->manifest['database_identity'] ?? null) !== A1PreparedFixtureGuard::identity()) {
            throw new RuntimeException('Manifest batch or A1 identity is invalid.');
        }
        $users = $this->ids($this->manifest['accounts'] ?? [], 'user_id');
        $providerIds = $this->manifest['provider_ids'] ?? [];
        $airportIds = $this->manifest['airport_ids'] ?? [];
        $aircraftIds = $this->manifest['aircraft_ids'] ?? [];
        $legIds = $this->manifest['empty_leg_ids'] ?? [];
        $publicationIds = $this->manifest['publication_ids'] ?? [];
        $bookingIds = $this->manifest['booking_ids'] ?? [];
        $attemptIds = $this->manifest['payment_attempt_ids'] ?? [];
        $refundIds = $this->manifest['refund_ids'] ?? [];
        $templateIds = $this->manifest['template_ids'] ?? [];
        $contractIds = $this->manifest['contract_ids'] ?? [];
        $documentIds = $this->manifest['document_ids'] ?? [];
        foreach (['user' => $users, 'provider' => $providerIds, 'airport' => $airportIds, 'aircraft' => $aircraftIds, 'leg' => $legIds, 'publication' => $publicationIds, 'booking' => $bookingIds, 'attempt' => $attemptIds, 'refund' => $refundIds, 'template' => $templateIds, 'contract' => $contractIds, 'document' => $documentIds] as $kind => $ids) {
            if (count($ids) !== count(array_unique($ids)) || count(array_filter($ids, fn ($id) => ! is_numeric($id) || (int) $id < 1)) > 0) {
                throw new RuntimeException('Manifest contains invalid or duplicate '.$kind.' IDs.');
            }
        }
        $userRows = $users ? DB::table('users')->whereIn('id', $users)->get(['id', 'email', 'name']) : collect();
        foreach ($userRows as $row) {
            if (! Str::endsWith((string) $row->email, '.'.$token.'@example.test') || ! Str::startsWith((string) $row->name, 'A1 Fixture ')) {
                throw new RuntimeException('A manifest user does not carry this batch synthetic marker.');
            }
        }
        $providerRows = $providerIds ? DB::table('providers')->whereIn('id', $providerIds)->get(['id', 'user_id', 'company_name']) : collect();
        foreach ($providerRows as $row) {
            if (! in_array((int) $row->user_id, $users, true) || ! str_contains((string) $row->company_name, $batch)) throw new RuntimeException('Provider ownership does not match the synthetic batch.');
        }
        $aircraftRows = $aircraftIds ? DB::table('aircraft')->whereIn('id', $aircraftIds)->get(['id', 'provider_id']) : collect();
        foreach ($aircraftRows as $row) if (! in_array((int) $row->provider_id, $providerIds, true)) throw new RuntimeException('Aircraft ownership does not match this batch.');
        $legRows = $legIds ? DB::table('empty_legs')->whereIn('id', $legIds)->get(['id', 'provider_id', 'aircraft_id']) : collect();
        foreach ($legRows as $row) if (! in_array((int) $row->provider_id, $providerIds, true) || ! in_array((int) $row->aircraft_id, $aircraftIds, true)) throw new RuntimeException('Empty Leg ownership does not match this batch.');
        $publicationRows = $publicationIds ? DB::table('empty_leg_publications')->whereIn('id', $publicationIds)->pluck('empty_leg_id')->all() : [];
        foreach ($publicationRows as $id) if (! in_array((int) $id, $legIds, true)) throw new RuntimeException('Publication is not attached to a manifest Empty Leg.');
        $bookingRows = $bookingIds ? DB::table('empty_leg_bookings')->whereIn('id', $bookingIds)->get(['id', 'publication_id', 'client_id']) : collect();
        foreach ($bookingRows as $row) if (! in_array((int) $row->publication_id, $publicationIds, true) || ! in_array((int) $row->client_id, $users, true)) throw new RuntimeException('Booking is not attached to manifest publication and client IDs.');
        $attemptRows = $attemptIds ? DB::table('empty_leg_payment_attempts')->whereIn('id', $attemptIds)->pluck('booking_id')->all() : [];
        foreach ($attemptRows as $id) if (! in_array((int) $id, $bookingIds, true)) throw new RuntimeException('Payment attempt is not attached to a manifest booking.');
        $refundRows = $refundIds ? DB::table('empty_leg_refunds')->whereIn('id', $refundIds)->get(['booking_id', 'payment_attempt_id', 'requested_by_user_id']) : collect();
        foreach ($refundRows as $row) if (! in_array((int) $row->booking_id, $bookingIds, true) || ! in_array((int) $row->payment_attempt_id, $attemptIds, true) || ($row->requested_by_user_id && ! in_array((int) $row->requested_by_user_id, $users, true))) throw new RuntimeException('Refund ownership does not match this batch.');
        $templateRows = $templateIds ? DB::table('empty_leg_contract_templates')->whereIn('id', $templateIds)->get(['created_by_user_id', 'version']) : collect();
        foreach ($templateRows as $row) if (! in_array((int) $row->created_by_user_id, $users, true) || ! str_contains((string) $row->version, $this->shortBatch())) throw new RuntimeException('Template ownership/version does not match this batch.');
        $contractRows = $contractIds ? DB::table('empty_leg_contracts')->whereIn('id', $contractIds)->pluck('empty_leg_booking_id')->all() : [];
        foreach ($contractRows as $id) if (! in_array((int) $id, $bookingIds, true)) throw new RuntimeException('Contract is not attached to a manifest booking.');
        $documentRows = $documentIds ? DB::table('empty_leg_contract_documents')->whereIn('id', $documentIds)->get(['contract_id', 'pdf_private_path']) : collect();
        foreach ($documentRows as $row) if (! in_array((int) $row->contract_id, $contractIds, true) || ! in_array((string) $row->pdf_private_path, $this->manifest['document_paths'] ?? [], true)) throw new RuntimeException('Contract document/path does not match the manifest.');
        if ($airportIds && DB::table('aircraft')->whereIn('base_airport_id', $airportIds)->whereNotIn('id', $aircraftIds ?: [0])->exists()) throw new RuntimeException('A manifest airport is referenced by an aircraft outside this batch.');
        if ($airportIds && DB::table('empty_legs')->where(fn ($query) => $query->whereIn('origin_airport_id', $airportIds)->orWhereIn('destination_airport_id', $airportIds))->whereNotIn('id', $legIds ?: [0])->exists()) throw new RuntimeException('A manifest airport is referenced by an Empty Leg outside this batch.');
        if ($publicationIds && DB::table('empty_leg_bookings')->whereIn('publication_id', $publicationIds)->whereNotIn('id', $bookingIds ?: [0])->exists()) throw new RuntimeException('A publication has a booking outside this manifest.');
        if ($bookingIds && DB::table('empty_leg_payment_attempts')->whereIn('booking_id', $bookingIds)->whereNotIn('id', $attemptIds ?: [0])->exists()) throw new RuntimeException('A booking has a payment attempt outside this manifest.');
        if ($attemptIds && DB::table('empty_leg_refunds')->whereIn('payment_attempt_id', $attemptIds)->whereNotIn('id', $refundIds ?: [0])->exists()) throw new RuntimeException('A payment attempt has a refund outside this manifest.');
    }

    private function assertPrivateDocumentPaths(): void
    {
        if (($this->manifest['document_paths'] ?? []) === []) return;
        $diskConfig = config('filesystems.disks.charter_private');
        if (($diskConfig['driver'] ?? null) !== 'charter_private' || ($diskConfig['storage_driver'] ?? null) !== 'local') throw new RuntimeException('Private PDF cleanup is allowed only on the local charter_private storage driver.');
        $root = realpath((string) ($diskConfig['root'] ?? ''));
        if ($root === false) throw new RuntimeException('Private document root is unavailable.');
        foreach ($this->manifest['document_paths'] as $relativePath) {
            if (! is_string($relativePath) || $relativePath === '' || str_contains($relativePath, '..') || str_starts_with($relativePath, '/') || str_contains($relativePath, '\\')) throw new RuntimeException('Unsafe private PDF path in manifest.');
            $absolute = Storage::disk('charter_private')->path($relativePath);
            $parent = realpath(dirname($absolute));
            if ($parent !== false && ! str_starts_with($parent.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)) throw new RuntimeException('Private PDF path escapes the configured local storage root.');
            if (is_link($absolute)) throw new RuntimeException('Private PDF path is a symlink; refusing cleanup.');
        }
    }

    private function showBatchStatus(): int
    {
        $this->loadManifest((string) $this->option('batch'));
        $summary = [
            'batch' => $this->manifest['batch'], 'state' => $this->manifest['state'],
            'scenario_ids' => $this->manifest['scenario_ids'] ?? [],
            'post_create_fingerprint' => $this->manifest['post_create_fingerprint'] ?? null,
            'post_cleanup_fingerprint' => $this->manifest['post_cleanup_fingerprint'] ?? null,
        ];
        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    private function ids(array $rows, string $key): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($row) => is_array($row) ? (int) ($row[$key] ?? 0) : 0, $rows))));
    }

    private function loadManifest(string $batch): void
    {
        if (! Str::isUuid($batch)) throw new RuntimeException('A valid batch UUID is required.');
        $path = $this->manifestPath($batch);
        if (! is_file($path) || is_link($path)) throw new RuntimeException('Private fixture manifest not found.');
        $permissions = fileperms($path) & 0777;
        if ($permissions !== 0600) throw new RuntimeException('Private manifest permissions are not 0600.');
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($decoded['batch'] ?? null) !== $batch || ($decoded['synthetic_only'] ?? true) !== true) throw new RuntimeException('Manifest content did not match its batch.');
        $this->manifest = $decoded;
    }

    private function saveManifest(): void
    {
        $this->manifest['synthetic_only'] = true;
        $path = $this->manifestPath((string) $this->manifest['batch']);
        $temp = $path.'.tmp';
        if (file_put_contents($temp, json_encode($this->manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) throw new RuntimeException('Could not persist private fixture manifest.');
        chmod($temp, 0600);
        if (! rename($temp, $path)) throw new RuntimeException('Could not atomically update private fixture manifest.');
        chmod($path, 0600);
    }

    private function ensurePrivateDirectory(): void
    {
        if (! is_dir($this->manifestDirectory) && ! mkdir($this->manifestDirectory, 0700, true) && ! is_dir($this->manifestDirectory)) throw new RuntimeException('Could not create private manifest directory.');
        chmod($this->manifestDirectory, 0700);
    }

    private function manifestPath(string $batch): string
    {
        return $this->manifestDirectory.'/'.$batch.'.json';
    }

    private function shortBatch(): string
    {
        return str_replace('-', '', substr((string) ($this->manifest['batch'] ?? Str::uuid()), 0, 13));
    }
}
