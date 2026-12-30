<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CatalogoDisponibilidadEstatus;
use App\Modelos\IdentityVerification;
use App\Modelos\Notificacion;
use App\Modelos\Operacion;
use App\Modelos\Proveedor;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Jobs\DispatchProviderFlightRequestNotificationsJob;
use App\Servicios\RedAviation\ProviderFlightRequestNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PlataformaVuelosApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_can_register_activate_demo_and_create_flight_request(): void
    {
        $this->seed();

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Nuevo Cliente',
            'email' => 'nuevo@cliente.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $sessionToken = $register->json('token');

        $this->withToken($sessionToken)
            ->postJson('/api/v1/cliente/demo/activar')
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->withToken($sessionToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(2)->setTime(10, 30)->toIso8601String(),
                'passengers' => 4,
                'trip_type' => 'one_way',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    public function test_client_registration_persists_identity_documents_and_biometric_data(): void
    {
        config(['filesystems.identity_disk' => 's3']);
        $identityDisk = config('filesystems.identity_disk');

        Storage::fake('public');
        Storage::fake($identityDisk);

        $response = $this->post('/api/v1/auth/register', [
            'name' => 'Cliente Identidad',
            'email' => 'identidad@cliente.test',
            'phone' => '+52 555 010 1000',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
            'birth_date' => '1991-04-25',
            'nationality' => 'Mexicana',
            'client_type' => 'company',
            'company_name' => 'Cliente Identidad SA',
            'tax_id' => 'CID910425ABC',
            'document_type' => 'INE',
            'document_number' => 'ABC123456789',
            'document_issuing_country' => 'México',
            'identity_validation_required' => '1',
            'ine_curp' => 'TEST910425HDFXXX01',
            'ine_cic' => '123456789',
            'ine_ocr' => '987654321',
            'ine_scan_raw' => 'LECTURA INE DE PRUEBA',
            'ine_scan_status' => 'scanned',
            'identity_verification_status' => 'approved',
            'identity_verification_message' => 'Rostro validado correctamente.',
            'identity_verified' => '1',
            'face_detected' => '1',
            'faces_count' => '1',
            'face_confidence' => '99.50',
            'face_match_score' => '99.50',
            'liveness_score' => '98.10',
            'image_storage_score' => '100',
            'biometric_image_saved' => '1',
            'biometric_captured_at' => now()->toISOString(),
            'biometric_provider' => 'aws_rekognition',
            'biometric_template_type' => 'selfie-photo',
            'quality_brightness' => '82.10',
            'quality_sharpness' => '88.40',
            'pose_yaw' => '3.10',
            'pose_pitch' => '2.20',
            'pose_roll' => '1.50',
            'face_occluded' => '0',
            'ine_front' => UploadedFile::fake()->image('ine-front.jpg'),
            'ine_back' => UploadedFile::fake()->image('ine-back.jpg'),
            'selfie_biometric' => UploadedFile::fake()->image('selfie.jpg'),
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('user.email', 'identidad@cliente.test')
            ->assertJsonPath('user.identity_verification_status', 'pending')
            ->assertJsonPath('user.identity_verified', false)
            ->assertJsonPath('user.biometric_selfie_disk', $identityDisk);

        $user = Usuario::query()
            ->where('email', 'identidad@cliente.test')
            ->with('profile', 'identityVerifications')
            ->firstOrFail();

        $this->assertSame('INE', $user->profile?->document_type);
        $this->assertSame('ABC123456789', $user->profile?->document_number);
        $this->assertSame('company', $user->profile?->client_type);
        $this->assertSame('Cliente Identidad SA', $user->profile?->company_name);
        $this->assertSame('CID910425ABC', $user->profile?->tax_id);
        $this->assertSame('México', $user->profile?->document_issuing_country);
        $this->assertSame('TEST910425HDFXXX01', $user->profile?->ine_curp);
        $this->assertTrue((bool) $user->profile?->identity_validation_required);
        $this->assertNotNull($user->profile?->ine_front_path);
        $this->assertNotNull($user->profile?->ine_back_path);
        Storage::disk($identityDisk)->assertExists($user->profile->ine_front_path);
        Storage::disk($identityDisk)->assertExists($user->profile->ine_back_path);

        $verification = IdentityVerification::query()
            ->where('user_id', $user->id)
            ->first();

        $this->assertNotNull($verification);
        $this->assertSame('pending', $verification->status);
        $this->assertFalse($verification->identity_verified);
        $this->assertSame($identityDisk, $user->biometric_selfie_disk);
        $this->assertNotNull($user->biometric_selfie_uploaded_at);
        $this->assertNotNull($user->biometric_selfie_url);
        $this->assertNotNull($user->biometric_selfie_path);
        Storage::disk($identityDisk)->assertExists($user->biometric_selfie_path);
        $this->assertNotNull($verification->image_path);
        Storage::disk($identityDisk)->assertExists($verification->image_path);
    }


    public function test_client_registration_requires_ine_back_when_identity_validation_is_enabled(): void
    {
        Storage::fake('public');
        Storage::fake('private');

        $response = $this->post('/api/v1/auth/register', [
            'name' => 'Cliente INE Frontal',
            'email' => 'ine.frontal@cliente.test',
            'phone' => '+52 555 010 2000',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
            'birth_date' => '1992-08-14',
            'nationality' => 'Mexicana',
            'document_type' => 'INE',
            'document_number' => 'FRONTAL123456',
            'identity_validation_required' => '1',
            'ine_curp' => 'FRON920814HDFXXX02',
            'ine_scan_raw' => 'LECTURA INE FRONTAL',
            'ine_scan_status' => 'scanned',
            'identity_verification_status' => 'approved',
            'identity_verified' => '1',
            'face_detected' => '1',
            'ine_front' => UploadedFile::fake()->image('ine-front.jpg'),
            'selfie_biometric' => UploadedFile::fake()->image('selfie.jpg'),
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonPath('errors.ine_back.0', 'El reverso de la INE es obligatorio.');
    }


    public function test_client_registration_does_not_duplicate_accented_surname_when_full_name_and_last_name_overlap(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'DE JESUS KEVIN LAEL',
            'full_name' => '',
            'last_name' => 'de jesús',
            'email' => 'kevin.dejesus@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $response->assertJsonPath('user.name', 'KEVIN LAEL de jesús');

        $user = Usuario::query()->where('email', 'kevin.dejesus@test.com')->firstOrFail();

        $this->assertSame('KEVIN LAEL de jesús', $user->name);
    }

    public function test_passport_registration_accepts_front_image_without_curp(): void
    {
        Storage::fake('public');
        Storage::fake('private');

        $response = $this->post('/api/v1/auth/register', [
            'name' => 'Cliente Pasaporte',
            'email' => 'pasaporte@cliente.test',
            'phone' => '+52 555 010 3000',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
            'birth_date' => '1990-05-11',
            'nationality' => 'Mexicana',
            'document_type' => 'PASSPORT',
            'document_number' => 'X12345678',
            'document_issuing_country' => 'México',
            'identity_validation_required' => '1',
            'identity_verification_status' => 'approved',
            'identity_verified' => '1',
            'face_detected' => '1',
            'ine_front' => UploadedFile::fake()->image('passport.jpg'),
            'selfie_biometric' => UploadedFile::fake()->image('selfie.jpg'),
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('user.email', 'pasaporte@cliente.test');

        $user = Usuario::query()
            ->where('email', 'pasaporte@cliente.test')
            ->with('profile')
            ->firstOrFail();

        $this->assertSame('PASSPORT', $user->profile?->document_type);
        $this->assertSame('X12345678', $user->profile?->document_number);
        $this->assertSame('México', $user->profile?->document_issuing_country);
        $this->assertNull($user->profile?->ine_curp);
        $this->assertNotNull($user->profile?->ine_front_path);
        $this->assertNull($user->profile?->ine_back_path);
    }

    public function test_registration_identification_upload_can_be_saved_before_register_and_attached_on_signup(): void
    {
        Storage::fake('s3');

        $uploadResponse = $this->post('/api/v1/auth/registration/identification', [
            'file' => UploadedFile::fake()->create('identificacion.pdf', 150, 'application/pdf'),
            'document_name' => 'Identificación oficial',
            'document_type' => 'PASSPORT',
            'document_category' => 'user_identification',
            'document_slot' => 'official_identification',
            'full_name' => 'Cliente PDF',
            'phone' => '+52 555 000 0000',
            'birth_date' => '1990-01-10',
            'document_number' => 'ABC123456',
            'nationality' => 'Mexicana',
            'requires_identity_validation' => '1',
            'document_issuing_country' => 'México',
        ])->assertCreated();

        $documentId = $uploadResponse->json('document.id');
        $storagePath = $uploadResponse->json('document.storage_path');

        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente PDF',
            'email' => 'cliente.pdf@test.com',
            'phone' => '+52 555 000 0000',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
            'birth_date' => '1990-01-10',
            'nationality' => 'Mexicana',
            'document_type' => 'PASSPORT',
            'document_number' => 'ABC123456',
            'document_issuing_country' => 'México',
            'identity_validation_required' => '1',
            'identification_document_id' => $documentId,
            'identity_verification_status' => 'approved',
            'identity_verified' => '1',
            'selfie_biometric' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertCreated();

        $registerResponse->assertJsonPath('user.email', 'cliente.pdf@test.com');

        $user = Usuario::query()
            ->where('email', 'cliente.pdf@test.com')
            ->with('profile')
            ->firstOrFail();

        $officialIdentification = $user->profile?->tax_data['official_identification'] ?? null;

        $this->assertIsArray($officialIdentification);
        $this->assertSame($documentId, $officialIdentification['id'] ?? null);
        $this->assertSame('s3', $officialIdentification['storage_disk'] ?? null);
        $this->assertSame($storagePath, $officialIdentification['storage_path'] ?? null);
        Storage::disk('s3')->assertExists($storagePath);
    }

    public function test_red_aviation_client_flow_creates_blind_request_and_chat(): void
    {
        $this->seed();

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Red',
            'email' => 'cliente.red@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $sessionToken = $register->json('token');

        $this->withToken($sessionToken)
            ->postJson('/api/v1/subscriptions/start-trial')
            ->assertCreated()
            ->assertJsonPath('subscription_status', 'demo_activa');

        $response = $this->withToken($sessionToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(3)->toISOString(),
                'passengers' => 4,
                'aircraft_type' => 'light_jet',
                'requirements' => ['wifi' => true],
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('flight_request.status', 'provider_pending');

        $this->assertNotNull($response->json('chat_id'));
    }

    public function test_red_aviation_client_request_defers_provider_notifications_until_after_response(): void
    {
        $this->seed();

        $aircraft = Aeronave::where('registration', 'XA-LJ45')->firstOrFail();
        $expectedRecipients = Usuario::query()
            ->where('provider_id', $aircraft->provider_id)
            ->count();
        $initialNotificationCount = Notificacion::query()
            ->where('provider_id', $aircraft->provider_id)
            ->where('type', 'flight.request.created')
            ->count();

        $this->assertGreaterThan(0, $expectedRecipients);

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Diferido',
            'email' => 'cliente.deferido@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $sessionToken = $register->json('token');

        $this->withToken($sessionToken)
            ->postJson('/api/v1/subscriptions/start-trial')
            ->assertCreated();

        $response = $this->withToken($sessionToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(4)->toISOString(),
                'passengers' => 4,
                'aircraft_type' => 'light_jet',
                'provider_id' => $aircraft->provider_id,
                'aircraft_id' => $aircraft->id,
                'final_price' => 15620,
                'total' => 15620,
                'estimated_total' => 15620,
                'selected_card_price' => 15620,
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $flightRequestId = $response->json('flight_request.id');

        app(DeferredCallbackCollection::class)->invoke();

        $notifications = Notificacion::query()
            ->where('provider_id', $aircraft->provider_id)
            ->where('type', 'flight.request.created')
            ->get();

        $this->assertCount($initialNotificationCount + 1, $notifications);
        $this->assertSame(
            $flightRequestId,
            data_get($notifications->sortByDesc('id')->first()?->payload, 'request_id')
        );
    }

    public function test_red_aviation_client_request_queues_provider_notifications_and_service_persists_them(): void
    {
        $this->seed();
        Queue::fake();

        $aircraft = Aeronave::where('registration', 'XA-LJ45')->firstOrFail();
        $expectedRecipients = Usuario::query()
            ->where('provider_id', $aircraft->provider_id)
            ->count();
        $initialNotificationCount = Notificacion::query()
            ->where('provider_id', $aircraft->provider_id)
            ->where('type', 'flight.request.created')
            ->count();

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Queue',
            'email' => 'cliente.queue@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $sessionToken = $register->json('token');

        $this->withToken($sessionToken)
            ->postJson('/api/v1/subscriptions/start-trial')
            ->assertCreated();

        $response = $this->withToken($sessionToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(4)->toISOString(),
                'passengers' => 4,
                'aircraft_type' => 'light_jet',
                'provider_id' => $aircraft->provider_id,
                'aircraft_id' => $aircraft->id,
                'final_price' => 15620,
                'total' => 15620,
                'estimated_total' => 15620,
                'selected_card_price' => 15620,
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $flightRequestId = (int) $response->json('flight_request.id');

        Queue::assertPushed(DispatchProviderFlightRequestNotificationsJob::class, function ($job) use ($flightRequestId) {
            return $job->flightRequestId === $flightRequestId;
        });

        $this->assertSame(
            $initialNotificationCount,
            Notificacion::query()
                ->where('provider_id', $aircraft->provider_id)
                ->where('type', 'flight.request.created')
                ->count()
        );

        app(ProviderFlightRequestNotificationService::class)->dispatchForFlightRequest($flightRequestId);

        $notifications = Notificacion::query()
            ->where('provider_id', $aircraft->provider_id)
            ->where('type', 'flight.request.created')
            ->get();

        $this->assertCount($initialNotificationCount + 1, $notifications);
        $this->assertSame(
            $flightRequestId,
            data_get($notifications->sortByDesc('id')->first()?->payload, 'request_id')
        );
    }

    public function test_red_aviation_client_request_is_idempotent_with_same_key(): void
    {
        $this->seed();
        Queue::fake();

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Idempotente',
            'email' => 'cliente.idempotente@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $sessionToken = $register->json('token');

        $this->withToken($sessionToken)
            ->postJson('/api/v1/subscriptions/start-trial')
            ->assertCreated();

        $payload = [
            'origin' => 'MMMX',
            'destination' => 'MMUN',
            'departure_datetime' => now()->addDays(4)->toISOString(),
            'passengers' => 4,
            'aircraft_type' => 'light_jet',
            'requirements' => ['wifi' => true],
            'idempotency_key' => 'payload-key-should-be-overridden',
        ];

        $firstResponse = $this->withToken($sessionToken)
            ->withHeader('Idempotency-Key', '11111111-1111-4111-8111-111111111111')
            ->postJson('/api/v1/client/flight-requests', $payload)
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_exists', false);

        $firstFlightRequestId = (int) $firstResponse->json('flight_request.id');
        $firstChatId = (int) $firstResponse->json('chat_id');

        $secondResponse = $this->withToken($sessionToken)
            ->withHeader('Idempotency-Key', '11111111-1111-4111-8111-111111111111')
            ->postJson('/api/v1/client/flight-requests', $payload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_exists', true)
            ->assertJsonPath('message', 'La solicitud ya había sido registrada.');

        $this->assertSame($firstFlightRequestId, (int) $secondResponse->json('flight_request.id'));
        $this->assertSame($firstChatId, (int) $secondResponse->json('chat_id'));
        $this->assertSame(1, SolicitudVuelo::query()->where('client_id', $register->json('user.id'))->count());
        $this->assertSame(1, \App\Modelos\ChatProtegido::query()->where('flight_request_id', $firstFlightRequestId)->count());

        Queue::assertPushed(DispatchProviderFlightRequestNotificationsJob::class, 1);
    }

    public function test_red_aviation_client_request_reuses_active_request_for_same_aircraft_and_itinerary(): void
    {
        $this->seed();
        Queue::fake();

        $provider = Proveedor::factory()->create([
            'approval_status' => 'approved',
        ]);

        $aircraft = Aeronave::factory()->create([
            'provider_id' => $provider->id,
            'status' => 'active',
            'category' => 'Light Jet',
            'capacity' => 6,
            'base_airport' => 'MMMX',
        ]);

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Duplicado Protegido',
            'email' => 'cliente.duplicado.protegido@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $sessionToken = $register->json('token');

        $this->withToken($sessionToken)
            ->postJson('/api/v1/subscriptions/start-trial')
            ->assertCreated();

        $departure = now()->addDays(6)->setTime(17, 0, 0);
        $payload = [
            'origin' => 'MMMX',
            'destination' => 'MMUN',
            'departure_datetime' => $departure->toISOString(),
            'passengers' => 1,
            'trip_type' => 'one_way',
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'legs' => [[
                'leg_order' => 1,
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => $departure->toISOString(),
            ]],
        ];

        $firstResponse = $this->withToken($sessionToken)
            ->withHeader('Idempotency-Key', '22222222-1111-4111-8111-111111111111')
            ->postJson('/api/v1/client/flight-requests', $payload)
            ->assertCreated()
            ->assertJsonPath('already_exists', false);

        $secondResponse = $this->withToken($sessionToken)
            ->withHeader('Idempotency-Key', '33333333-1111-4111-8111-111111111111')
            ->postJson('/api/v1/client/flight-requests', $payload)
            ->assertOk()
            ->assertJsonPath('already_exists', true)
            ->assertJsonPath('message', 'La solicitud ya habia sido registrada para esta aeronave.');

        $flightRequestId = (int) $firstResponse->json('flight_request.id');

        $this->assertSame($flightRequestId, (int) $secondResponse->json('flight_request.id'));
        $this->assertSame(
            1,
            SolicitudVuelo::query()
                ->where('client_id', $register->json('user.id'))
                ->where('assigned_aircraft_id', $aircraft->id)
                ->count()
        );

        // A fresh submission after explicit provider acceptance must not be
        // deduplicated into the accepted request from the earlier selection.
        app(\App\Servicios\Reservas\ProviderAcceptanceService::class)
            ->accept($flightRequestId, $provider->id, 0, false);

        $thirdResponse = $this->withToken($sessionToken)
            ->withHeader('Idempotency-Key', '44444444-1111-4111-8111-111111111111')
            ->postJson('/api/v1/client/flight-requests', $payload)
            ->assertCreated()
            ->assertJsonPath('already_exists', false)
            ->assertJsonPath('flight_request.workflow_status', 'provider_pending');

        $this->assertNotSame($flightRequestId, (int) $thirdResponse->json('flight_request.id'));
        $this->assertSame('aceptada', SolicitudVuelo::query()->findOrFail($flightRequestId)->workflow_status);
        $this->assertSame(
            2,
            SolicitudVuelo::query()
                ->where('client_id', $register->json('user.id'))
                ->where('assigned_aircraft_id', $aircraft->id)
                ->count()
        );

        Queue::assertPushed(DispatchProviderFlightRequestNotificationsJob::class, 2);
    }

    public function test_admin_can_grant_trial_to_client_and_unlock_flight_requests(): void
    {
        $this->seed();

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk();

        $adminToken = $adminLogin->json('token');

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Bloqueado',
            'email' => 'cliente.bloqueado@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $clientToken = $register->json('token');
        $clientId = $register->json('user.id');

        $this->withToken($clientToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(3)->toISOString(),
                'passengers' => 4,
            ])
            ->assertStatus(402)
            ->assertJsonPath('message', 'Necesitas demo activa o suscripcion vigente.');

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/users/{$clientId}/grant-trial")
            ->assertCreated()
            ->assertJsonPath('message', 'Demo comercial activada correctamente.')
            ->assertJsonPath('access.has_access', true)
            ->assertJsonPath('access.demo.status', 'active');

        $this->withToken($clientToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(3)->toISOString(),
                'passengers' => 4,
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    public function test_admin_can_fetch_detailed_user_record(): void
    {
        $this->seed();

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk();

        $adminToken = $adminLogin->json('token');

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Detalle',
            'email' => 'cliente.detalle@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $clientId = $register->json('user.id');

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/users/{$clientId}")
            ->assertOk()
            ->assertJsonPath('user.id', $clientId)
            ->assertJsonPath('user.email', 'cliente.detalle@test.com')
            ->assertJsonStructure([
                'success',
                'user' => [
                    'id',
                    'name',
                    'email',
                    'roles',
                    'profile',
                    'access',
                    'identity_verifications',
                ],
            ]);
    }

    public function test_admin_user_lists_expose_consistent_biometric_selfie_state(): void
    {
        config(['filesystems.identity_disk' => 's3']);
        Storage::fake(config('filesystems.identity_disk'));
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $register = $this->post('/api/v1/auth/register', [
            'name' => 'Cliente Selfie Admin',
            'email' => 'cliente.selfie.admin@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
            'identity_verification_status' => 'approved',
            'identity_verified' => '1',
            'face_detected' => '1',
            'biometric_image_saved' => '1',
            'selfie_biometric' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertCreated();

        $clientId = $register->json('user.id');

        foreach ([
            ['/api/v1/admin/users', 'users.data'],
            ['/api/v1/admin/clientes', 'clients.data'],
        ] as [$endpoint, $collectionPath]) {
            $response = $this->withToken($adminToken)->getJson($endpoint)->assertOk();
            $record = collect($response->json($collectionPath))->firstWhere('id', $clientId);

            $this->assertNotNull($record, "El usuario biometrico no fue devuelto por {$endpoint}.");
            $this->assertSame('pending', $record['identity_verification_status']);
            $this->assertFalse($record['identity_verified']);
            $this->assertTrue($record['biometric_image_saved']);
            $this->assertTrue($record['has_biometric_selfie']);
            $this->assertNotEmpty($record['biometric_selfie_path']);
            $this->assertNotEmpty($record['biometric_selfie_url']);
        }
    }


    public function test_admin_user_detail_exposes_signed_identity_asset_urls_when_files_exist(): void
    {
        config(['filesystems.identity_disk' => 's3']);
        $identityDisk = config('filesystems.identity_disk');

        Storage::fake($identityDisk);
        $this->seed();

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk();

        $adminToken = $adminLogin->json('token');

        $register = $this->post('/api/v1/auth/register', [
            'name' => 'Cliente Evidencia',
            'email' => 'cliente.evidencia@test.com',
            'phone' => '+52 555 010 1010',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
            'document_type' => 'INE',
            'document_number' => 'ABC123456789',
            'identity_validation_required' => '1',
            'ine_curp' => 'TEST910425HDFXXX01',
            'ine_scan_status' => 'scanned',
            'identity_verification_status' => 'approved',
            'identity_verified' => '1',
            'face_detected' => '1',
            'ine_front' => UploadedFile::fake()->image('ine-front.jpg'),
            'ine_back' => UploadedFile::fake()->image('ine-back.jpg'),
            'selfie_biometric' => UploadedFile::fake()->image('selfie.jpg'),
        ])->assertCreated();

        $clientId = $register->json('user.id');

        $user = Usuario::query()->with('profile')->findOrFail($clientId);
        $this->assertTrue(Storage::disk($identityDisk)->exists($user->profile->ine_front_path));
        $this->assertTrue(Storage::disk($identityDisk)->exists($user->profile->ine_back_path));
        $this->assertTrue(Storage::disk($identityDisk)->exists($user->biometric_selfie_path));

        $detail = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/users/{$clientId}")
            ->assertOk();

        $detail
            ->assertJsonPath('user.profile.ine_front_path', $user->profile->ine_front_path)
            ->assertJsonPath('user.profile.ine_back_path', $user->profile->ine_back_path);

        $this->assertNotEmpty((string) $detail->json('user.profile.ine_front_url'));
        $this->assertNotEmpty((string) $detail->json('user.profile.ine_back_url'));
        $this->assertNotEmpty((string) $detail->json('user.biometric_selfie_url'));
    }

    public function test_selected_provider_receives_request_in_provider_queue(): void
    {
        $this->seed();

        $aircraft = Aeronave::where('registration', 'XA-LJ45')->firstOrFail();

        $providerLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'proveedor@privateflights.test',
            'password' => 'password',
        ])->assertOk();

        $providerToken = $providerLogin->json('token');

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Cola',
            'email' => 'cliente.cola@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $clientToken = $register->json('token');

        $this->withToken($clientToken)
            ->postJson('/api/v1/subscriptions/start-trial')
            ->assertCreated();

        $requestResponse = $this->withToken($clientToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(3)->toISOString(),
                'passengers' => 4,
                'aircraft_type' => 'light_jet',
                'provider_id' => $aircraft->provider_id,
                'aircraft_id' => $aircraft->id,
                'final_price' => 15620,
                'total' => 15620,
                'estimated_total' => 15620,
                'selected_card_price' => 15620,
                'requirements' => ['wifi' => true],
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('accepted_quote.status', 'accepted')
            ->assertJsonPath('flight_request.workflow_status', 'provider_pending');

        $flightRequestId = $requestResponse->json('flight_request.id');
        $resolvedFinalPrice = (float) $requestResponse->json('flight_request.final_price');

        $this->assertDatabaseHas('flight_requests', [
            'id' => $flightRequestId,
            'assigned_provider_id' => $aircraft->provider_id,
            'assigned_aircraft_id' => $aircraft->id,
            'status' => 'pending',
            'workflow_status' => 'provider_pending',
        ]);

        $this->assertDatabaseHas('request_matches', [
            'flight_request_id' => $flightRequestId,
            'provider_id' => $aircraft->provider_id,
            'aircraft_id' => $aircraft->id,
            'status' => 'sent_to_provider',
        ]);

        $this->assertGreaterThan(0, $resolvedFinalPrice);
        $this->assertEquals(
            $resolvedFinalPrice,
            (float) SolicitudVuelo::query()->findOrFail($flightRequestId)->final_price
        );

        $this->withToken($providerToken)
            ->getJson('/api/v1/proveedor/mis-solicitudes')
            ->assertOk()
            ->assertJsonPath('requests.0.id', $flightRequestId)
            ->assertJsonPath('requests.0.provider_id', $aircraft->provider_id)
            ->assertJsonPath('requests.0.aircraft_id', $aircraft->id)
            ->assertJsonPath('requests.0.status', 'provider_pending')
            ->assertJsonPath('requests.0.workflow_status', 'provider_pending')
            ->assertJsonPath('requests.0.contract_status', null)
            ->assertJsonPath('requests.0.payment_status', null)
            ->assertJsonPath('requests.0.reservation', null)
            ->assertJsonPath('requests.0.operation', null);

        $providerMatch = SolicitudVuelo::query()->findOrFail($flightRequestId)
            ->matches()->where('provider_id', $aircraft->provider_id)->firstOrFail();
        $this->assertSame('sent_to_provider', $providerMatch->status);
        $this->assertNull($providerMatch->accepted_at);

        $this->withToken($providerToken)
            ->postJson('/api/v1/proveedor/solicitudes/'.$flightRequestId.'/aceptar')
            ->assertOk();

        $this->assertDatabaseHas('request_matches', [
            'flight_request_id' => $flightRequestId,
            'provider_id' => $aircraft->provider_id,
            'status' => 'accepted',
        ]);
        $this->assertNotNull($providerMatch->fresh()->accepted_at);
        $this->assertSame('aceptada', SolicitudVuelo::query()->findOrFail($flightRequestId)->workflow_status);
        $this->assertDatabaseHas('charter_notification_outbox', [
            'flight_request_id' => $flightRequestId,
            'event_type' => 'charter.provider_accepted',
        ]);
        $this->withToken($clientToken)
            ->getJson('/api/v1/client/flight-requests')
            ->assertOk()
            ->assertJsonPath('flight_requests.0.id', $flightRequestId)
            ->assertJsonPath('flight_requests.0.workflow_status', 'aceptada');
    }

    public function test_admin_can_list_requests_queue(): void
    {
        $this->seed();

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk();

        $adminToken = $adminLogin->json('token');

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/requests')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'requests' => [
                    '*' => [
                        'id',
                        'origin',
                        'destination',
                        'status',
                        'workflow_status',
                    ],
                ],
            ]);
    }

    public function test_admin_requests_include_assigned_crew_from_operation(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMMX',
            'destination' => 'MMTO',
            'departure_datetime' => now()->addDay(),
            'passengers' => 2,
            'trip_type' => 'one_way',
            'status' => 'matched',
            'workflow_status' => 'operador_asignado',
        ]);

        Operacion::query()->create([
            'flight_request_id' => $flightRequest->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'sobrecargo_user_id' => $sobrecargo->id,
            'status' => 'operador_asignado',
            'crew_status' => 'pending_crew_response',
        ]);

        $response = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/requests')
            ->assertOk();

        $requestPayload = collect($response->json('requests'))
            ->firstWhere('id', $flightRequest->id);

        $this->assertNotNull($requestPayload);
        $this->assertSame($sobrecargo->id, $requestPayload['crew_id']);
        $this->assertSame($sobrecargo->id, $requestPayload['sobrecargo_id']);
        $this->assertSame($sobrecargo->name, $requestPayload['crew_name']);
        $this->assertSame($sobrecargo->id, data_get($requestPayload, 'operation.sobrecargo_user_id'));
        $this->assertSame($sobrecargo->name, data_get($requestPayload, 'operation.sobrecargo.name'));
        $this->assertSame('pending_crew_response', $requestPayload['crew_status']);
        $this->assertIsArray(data_get($requestPayload, 'operation.timeline'));
    }

    public function test_admin_assign_promotes_flight_confirmed_request_to_tracking_live_when_crew_is_assigned(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMY',
            'departure_datetime' => now()->addDay(),
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
            ])
            ->assertOk();

        $this->assertDatabaseHas('flight_requests', [
            'id' => $flightRequest->id,
            'workflow_status' => 'tracking_live',
        ]);

        $this->assertDatabaseHas('operations', [
            'flight_request_id' => $flightRequest->id,
            'sobrecargo_user_id' => $sobrecargo->id,
            'status' => 'tracking_live',
            'crew_status' => 'pending_crew_response',
        ]);

        $requestPayload = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/requests')
            ->assertOk()
            ->json('requests');

        $matchedRequest = collect($requestPayload)->firstWhere('id', $flightRequest->id);

        $this->assertNotNull($matchedRequest);
        $this->assertSame('tracking_live', $matchedRequest['workflow_status']);
        $this->assertSame('tracking_live', data_get($matchedRequest, 'operation.status'));
        $this->assertFalse((bool) data_get($matchedRequest, 'operational_ready'));
    }

    public function test_admin_assign_persists_briefing_location_and_note_for_crew_assignment(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMX',
            'departure_datetime' => now()->addDay(),
            'passengers' => 2,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
                'presentation_time' => '08:30',
                'presentation_place' => 'FBO · Toluca',
                'note' => 'Briefing VIP confirmado.',
            ])
            ->assertOk();

        $flightRequest->refresh();
        $expectedPresentationTime = '08:30';

        $this->assertSame($expectedPresentationTime, data_get($flightRequest->visibility_payload, 'presentation_time'));
        $this->assertSame('FBO · Toluca', data_get($flightRequest->visibility_payload, 'presentation_place'));
        $this->assertSame('FBO · Toluca', data_get($flightRequest->visibility_payload, 'presentation_location'));
        $this->assertSame($expectedPresentationTime, data_get($flightRequest->visibility_payload, 'briefing.hora_presentacion'));
        $this->assertSame('FBO · Toluca', data_get($flightRequest->visibility_payload, 'briefing.lugar_presentacion'));
        $this->assertSame('Briefing VIP confirmado.', data_get($flightRequest->visibility_payload, 'crew_notes'));

        $this->assertDatabaseHas('operations', [
            'flight_request_id' => $flightRequest->id,
            'sobrecargo_user_id' => $sobrecargo->id,
            'crew_notes' => 'Briefing VIP confirmado.',
        ]);

        $requestPayload = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/requests')
            ->assertOk()
            ->json('requests');

        $matchedRequest = collect($requestPayload)->firstWhere('id', $flightRequest->id);

        $this->assertNotNull($matchedRequest);
        $this->assertSame($expectedPresentationTime, data_get($matchedRequest, 'presentation_time'));
        $this->assertSame('FBO · Toluca', data_get($matchedRequest, 'presentation_place'));
        $this->assertSame($expectedPresentationTime, data_get($matchedRequest, 'briefing.hora_presentacion'));
        $this->assertSame('FBO · Toluca', data_get($matchedRequest, 'briefing.lugar_presentacion'));
        $this->assertSame('Briefing VIP confirmado.', data_get($matchedRequest, 'operation.crew_notes'));
    }

    public function test_admin_assign_with_crew_rejects_requests_before_flight_confirmed(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMY',
            'departure_datetime' => now()->addDay(),
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'payment_confirmed',
            'visibility_payload' => [
                'operational_status' => 'payment_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sobrecargo_user_id']);

        $this->assertDatabaseMissing('operations', [
            'flight_request_id' => $flightRequest->id,
            'sobrecargo_user_id' => $sobrecargo->id,
            'status' => 'tracking_live',
        ]);
    }

    public function test_admin_reassign_updates_existing_operation_without_creating_duplicates(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $firstCrew = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $secondCrew = Usuario::factory()->create([
            'name' => 'Sobrecargo Reasignada',
            'email' => 'sobrecargo.reasignada@test.com',
            'role' => Usuario::ROLE_CLIENT,
            'operational_role' => Usuario::ROLE_SOBRECARGO,
            'status' => 'active',
        ]);
        $secondCrew->profile()->create([
            'user_id' => $secondCrew->id,
            'base_airport' => 'MMTO',
            'tax_data' => [
                'profile_state' => 'approved',
                'validation_status' => 'approved',
                'current_status' => 'active',
            ],
        ]);
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMX',
            'departure_datetime' => now()->addDay(),
            'passengers' => 2,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $firstCrew->id,
                'presentation_time' => '08:30',
                'presentation_place' => 'FBO · Toluca',
                'note' => 'Primer briefing.',
            ])
            ->assertOk();

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $secondCrew->id,
                'presentation_time' => '09:00',
                'presentation_place' => 'Hangar · Toluca',
                'note' => 'Reasignacion confirmada.',
            ])
            ->assertOk();

        $this->assertSame(1, Operacion::query()->where('flight_request_id', $flightRequest->id)->count());

        $this->assertDatabaseHas('operations', [
            'flight_request_id' => $flightRequest->id,
            'sobrecargo_user_id' => $secondCrew->id,
            'crew_notes' => 'Reasignacion confirmada.',
            'status' => 'tracking_live',
        ]);

        $flightRequest->refresh();
        $expectedPresentationTime = '09:00';

        $this->assertSame($expectedPresentationTime, data_get($flightRequest->visibility_payload, 'presentation_time'));
        $this->assertSame('Hangar · Toluca', data_get($flightRequest->visibility_payload, 'presentation_place'));
        $this->assertSame('Reasignacion confirmada.', data_get($flightRequest->visibility_payload, 'crew_notes'));
    }

    public function test_admin_assign_does_not_create_a_schedule_validation_window(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $departure = now()->addDay()->startOfDay()->addHours(16);

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMX',
            'departure_datetime' => $departure,
            'passengers' => 2,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
                'presentation_time' => '15:00',
            ])
            ->assertOk();

        $assignment = Operacion::query()
            ->where('flight_request_id', $flightRequest->id)
            ->firstOrFail()
            ->latestCrewAssignment()
            ->firstOrFail();

        $this->assertNotNull($assignment->assigned_at);
        $this->assertNull($assignment->response_deadline);
        $this->assertNull($assignment->presentation_time);
    }

    public function test_admin_assign_accepts_when_presentation_time_is_already_past(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $pastDeparture = now()->subHour();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMX',
            'departure_datetime' => $pastDeparture,
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
                'presentation_time' => $pastDeparture->format('H:i'),
            ])
            ->assertOk();

        $operation = Operacion::query()->where('flight_request_id', $flightRequest->id)->first();
        $this->assertNotNull($operation?->latestCrewAssignment()->first());
    }

    public function test_admin_assign_accepts_without_a_response_window(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $departure = now()->copy()->addHours(2);

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMX',
            'departure_datetime' => $departure,
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
                'presentation_time' => now()->copy()->addMinutes(30)->format('H:i'),
            ])
            ->assertOk();

        $operation = Operacion::query()->where('flight_request_id', $flightRequest->id)->first();
        $this->assertNotNull($operation?->latestCrewAssignment()->first());
    }

    public function test_admin_assign_uses_departure_datetime_as_truth_even_when_visibility_payload_has_stale_presentation_snapshots(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $departure = now()->copy()->addHours(6);

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMGL',
            'destination' => 'MMTO',
            'departure_datetime' => $departure,
            'passengers' => 2,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'presentation_time' => '11:00',
                'briefing' => [
                    'salida' => '2026-08-17T11:00:00.000000Z',
                    'hora_presentacion' => '11:00',
                ],
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
                'presentation_time' => '11:00',
                'presentation_place' => 'FBO · Guadalajara',
                'note' => 'Snapshot viejo.',
            ])
            ->assertOk();

        $flightRequest->refresh();
        $assignment = Operacion::query()
            ->where('flight_request_id', $flightRequest->id)
            ->firstOrFail()
            ->latestCrewAssignment()
            ->firstOrFail();
        $this->assertNull($assignment->presentation_time);
        $this->assertSame('11:00', data_get($flightRequest->visibility_payload, 'presentation_time'));
        $this->assertSame('11:00', data_get($flightRequest->visibility_payload, 'briefing.hora_presentacion'));
    }

    public function test_admin_assign_accepts_past_departure_even_when_visibility_payload_has_a_future_snapshot(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $pastDeparture = now()->copy()->subMinutes(30);

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMX',
            'departure_datetime' => $pastDeparture,
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'presentation_time' => now()->copy()->addHours(2)->format('H:i'),
                'briefing' => [
                    'salida' => now()->copy()->addHours(2)->utc()->toIso8601String(),
                    'hora_presentacion' => now()->copy()->addHour()->format('H:i'),
                ],
            ],
        ]);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/requests/{$flightRequest->id}/assign", [
                'provider_id' => $provider->id,
                'aircraft_id' => $aircraft->id,
                'sobrecargo_user_id' => $sobrecargo->id,
                'presentation_time' => now()->copy()->addHour()->format('H:i'),
            ])
            ->assertOk();

        $operation = Operacion::query()->where('flight_request_id', $flightRequest->id)->first();
        $this->assertNotNull($operation?->latestCrewAssignment()->first());
    }

    public function test_admin_workflow_endpoint_promotes_to_tracking_live_when_operation_already_has_crew(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMY',
            'departure_datetime' => now()->addDay(),
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'matched',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        Operacion::query()->create([
            'flight_request_id' => $flightRequest->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'sobrecargo_user_id' => $sobrecargo->id,
            'status' => 'operador_asignado',
            'crew_status' => 'pending_crew_response',
        ]);

        $response = $this->withToken($adminToken)
            ->putJson("/api/v1/admin/requests/{$flightRequest->id}/workflow", [
                'workflow_status' => 'flight_confirmed',
                'contract_status' => 'signed',
                'notes' => 'Presentacion 15:00',
            ])
            ->assertOk();

        $this->assertSame('tracking_live', $response->json('request.workflow_status'));
        $this->assertSame('tracking_live', $response->json('request.operation.status'));

        $this->assertDatabaseHas('flight_requests', [
            'id' => $flightRequest->id,
            'workflow_status' => 'tracking_live',
        ]);

        $this->assertDatabaseHas('operations', [
            'flight_request_id' => $flightRequest->id,
            'sobrecargo_user_id' => $sobrecargo->id,
            'status' => 'tracking_live',
        ]);
    }

    public function test_admin_workflow_endpoint_rejects_tracking_live_without_assigned_crew(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMY',
            'departure_datetime' => now()->addDay(),
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        Operacion::query()->create([
            'flight_request_id' => $flightRequest->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'status' => 'flight_confirmed',
        ]);

        $this->withToken($adminToken)
            ->putJson("/api/v1/admin/requests/{$flightRequest->id}/workflow", [
                'workflow_status' => 'tracking_live',
                'notes' => 'Intento sin sobrecargo',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['workflow_status']);
    }

    public function test_provider_release_promotes_operational_ready_only_to_flight_confirmed_without_assigned_crew(): void
    {
        $this->seed();

        $providerToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'proveedor@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $providerUser = Usuario::query()->where('email', 'proveedor@privateflights.test')->firstOrFail();
        $provider = $providerUser->provider()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMY',
            'departure_datetime' => now()->addDay(),
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'payment_confirmed',
            'visibility_payload' => [
                'operational_status' => 'payment_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $response = $this->withToken($providerToken)
            ->putJson("/api/v1/proveedor/solicitudes/{$flightRequest->id}/release-provider", [
                'provider_operational_release' => [
                    'status' => 'operational_ready',
                    'aircraft_id' => $aircraft->id,
                    'aircraft_label' => $aircraft->model,
                ],
                'operational_ready' => true,
            ])
            ->assertOk();

        $this->assertSame('flight_confirmed', $response->json('request.workflow_status'));
        $this->assertSame('Confirmada', $response->json('operation.status'));

        $this->assertDatabaseHas('flight_requests', [
            'id' => $flightRequest->id,
            'workflow_status' => 'flight_confirmed',
        ]);
    }

    public function test_provider_release_rejects_tracking_live_without_assigned_crew(): void
    {
        $this->seed();

        $providerToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'proveedor@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $providerUser = Usuario::query()->where('email', 'proveedor@privateflights.test')->firstOrFail();
        $provider = $providerUser->provider()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMTO',
            'destination' => 'MMMY',
            'departure_datetime' => now()->addDay(),
            'passengers' => 1,
            'trip_type' => 'one_way',
            'status' => 'flight_confirmed',
            'workflow_status' => 'flight_confirmed',
            'visibility_payload' => [
                'operational_status' => 'flight_confirmed',
                'operational_ready' => false,
            ],
        ]);

        $this->withToken($providerToken)
            ->putJson("/api/v1/proveedor/solicitudes/{$flightRequest->id}/release-provider", [
                'provider_operational_release' => [
                    'status' => 'operational_ready',
                    'aircraft_id' => $aircraft->id,
                    'aircraft_label' => $aircraft->model,
                ],
                'workflow_status' => 'tracking_live',
                'operational_ready' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['workflow_status']);
    }

    public function test_preview_quote_applies_iva_only_to_taxable_flight_amount(): void
    {
        $this->seed();

        $aircraft = Aeronave::where('registration', 'XA-LJ45')->firstOrFail();
        $aircraft->update([
            'airport_expenses_usd' => 1000,
        ]);

        $response = $this->postJson('/api/v1/client/quotes/preview', [
            'origin' => 'MMMX',
            'destination' => 'MMUN',
            'departure_datetime' => now()->addDays(3)->toISOString(),
            'passengers' => 4,
            'trip_type' => 'one_way',
            'include_iva' => true,
            'airport_expenses' => true,
            'apply_margin' => false,
        ])->assertOk();

        $quote = collect($response->json('matches'))
            ->firstWhere('aircraft_id', $aircraft->id);

        $this->assertNotNull($quote);
        $this->assertSame(1000.0, (float) $quote['airport_expenses']);

        $subtotal = (float) $quote['subtotal'];
        $airportExpenses = (float) $quote['airport_expenses'];
        $taxableSubtotal = (float) $quote['pricing_breakdown']['taxable_subtotal'];
        $taxes = (float) $quote['taxes'];
        $total = (float) $quote['total'];
        $finalPrice = (float) $quote['pricing_breakdown']['final_price'];

        $this->assertEquals(round($subtotal - $airportExpenses, 2), round($taxableSubtotal, 2));
        $this->assertEquals(round($taxableSubtotal * 0.16, 2), round($taxes, 2));
        $this->assertEquals(round($finalPrice, 2), round($total, 2));
    }

    public function test_multi_leg_preview_keeps_minimum_hours_informational(): void
    {
        $this->seed();

        $aircraft = Aeronave::where('registration', 'XA-LJ45')->firstOrFail();

        $response = $this->postJson('/api/v1/client/quotes/preview', [
            'origin' => 'MMMX',
            'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(3)->toISOString(),
            'passengers' => 4,
            'trip_type' => 'multi_leg',
            'include_iva' => false,
            'airport_expenses' => false,
            'apply_margin' => false,
            'requirements' => [
                [
                    'origin' => 'MMTO',
                    'destination' => 'MMMX',
                    'departure_datetime' => now()->addDays(3)->addHours(3)->toISOString(),
                ],
            ],
        ])->assertOk();

        $quote = collect($response->json('matches'))
            ->firstWhere('aircraft_id', $aircraft->id);

        $this->assertNotNull($quote);
        $this->assertSame('multi_leg', $quote['pricing_breakdown']['trip_type']);
        $this->assertSame(2.0, (float) $quote['pricing_breakdown']['minimum_hours']);
        $this->assertEqualsWithDelta(
            (float) $quote['pricing_breakdown']['display_route_hours'],
            (float) $quote['pricing_breakdown']['billable_hours'],
            0.0000001,
        );
        $this->assertSame(
            round((float) $quote['pricing_breakdown']['display_route_hours'] * 5200.0, 2),
            (float) $quote['pricing_breakdown']['client_flight_cost'],
        );

        foreach ($quote['pricing_breakdown']['client_leg_pricing'] as $legPricing) {
            $this->assertSame(0.0, (float) $legPricing['minimum_hours']);
        }
    }

    public function test_multi_leg_preview_close_route_does_not_add_a_commercial_leg(): void
    {
        $this->seed();

        $response = $this->postJson('/api/v1/client/quotes/preview', [
            'origin' => 'MMMX',
            'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(3)->toISOString(),
            'return_datetime' => now()->addDays(4)->toISOString(),
            'passengers' => 4,
            'trip_type' => 'multi_leg',
            'return_to_origin' => true,
            'requirements' => [
                [
                    'origin' => 'MMTO',
                    'destination' => 'MMSD',
                    'departure_datetime' => now()->addDays(3)->addHours(3)->toISOString(),
                ],
            ],
        ])->assertOk();

        $response->assertJsonPath('segment_count', 2);
        $response->assertJsonPath('legs.1.origin', 'MMTO');
        $response->assertJsonPath('legs.1.destination', 'MMSD');

        $quote = collect($response->json('matches'))->first();

        $this->assertNotNull($quote);
        $this->assertCount(2, $quote['pricing_breakdown']['client_leg_pricing']);
    }

    public function test_red_aviation_chat_blocks_contact_leaks(): void
    {
        $this->seed();

        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Cliente Protegido',
            'email' => 'cliente.protegido@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'client',
        ])->assertCreated();

        $sessionToken = $register->json('token');

        $this->withToken($sessionToken)
            ->postJson('/api/v1/subscriptions/start-trial')
            ->assertCreated();

        $requestResponse = $this->withToken($sessionToken)
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX',
                'destination' => 'MMUN',
                'departure_datetime' => now()->addDays(5)->toISOString(),
                'passengers' => 3,
            ])
            ->assertCreated();

        $chatId = $requestResponse->json('chat_id');

        $this->withToken($sessionToken)
            ->postJson("/api/v1/chats/{$chatId}/messages", [
                'message' => 'Escribeme por WhatsApp al +52 55 1234 5678 o correo test@example.com',
            ])
            ->assertCreated()
            ->assertJsonPath('message.has_blocked_content', true);

        $this->assertGreaterThanOrEqual(2, \App\Modelos\BanderaAntiBroker::count());
    }

    public function test_login_returns_dashboard_and_effective_role_context(): void
    {
        $this->seed();

        $clientLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'cliente@privateflights.test',
            'password' => 'password',
        ])->assertOk();

        $clientLogin
            ->assertJsonPath('login_context.effective_role', 'client')
            ->assertJsonPath('login_context.dashboard', '/client/dashboard')
            ->assertCookie('red_aviation_session');

        $sobrecargoLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk();

        $sobrecargoLogin
            ->assertJsonPath('login_context.effective_role', 'sobrecargo')
            ->assertJsonPath('login_context.dashboard', '/sobrecargo/dashboard')
            ->assertCookie('red_aviation_session');

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk();

        $adminLogin
            ->assertJsonPath('login_context.effective_role', 'admin')
            ->assertJsonPath('login_context.dashboard', '/admin/dashboard')
            ->assertCookie('red_aviation_session');
    }

    public function test_authenticated_user_can_request_redirect_dashboard(): void
    {
        $this->seed();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk();

        $sessionToken = $login->json('token');

        $this->withToken($sessionToken)
            ->getJson('/api/v1/auth/redirect-dashboard')
            ->assertOk()
            ->assertJsonPath('dashboard', '/sobrecargo/dashboard')
            ->assertJsonPath('login_context.effective_role', 'sobrecargo');
    }

    public function test_sobrecargo_can_store_incident_in_backend_using_frontend_payload_shape(): void
    {
        $this->seed();

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $provider = Proveedor::query()->firstOrFail();
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMMX',
            'destination' => 'MMTO',
            'departure_datetime' => now()->addDay(),
            'passengers' => 4,
            'trip_type' => 'one_way',
            'status' => 'matched',
            'workflow_status' => 'operador_asignado',
        ]);

        $operation = Operacion::query()->create([
            'flight_request_id' => $flightRequest->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'sobrecargo_user_id' => $sobrecargo->id,
            'status' => 'flight_confirmed',
            'crew_status' => 'crew_confirmed',
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk();

        $token = $login->json('token');

        $this->withToken($token)
            ->postJson('/api/v1/sobrecargo/incidents', [
                'operation_id' => $operation->id,
                'type' => 'Cabina',
                'flight' => 'OPS-'.$operation->id,
                'priority' => 'Alta',
                'phase' => 'En vuelo',
                'status' => 'Escalada',
                'comment' => 'Prueba de incidencia desde sobrecargo.',
                'description' => 'Prueba de incidencia desde sobrecargo.',
                'evidence' => 'cabina-test.jpg',
                'action_taken' => 'Escalado',
            ])
            ->assertCreated()
            ->assertJsonPath('incident.operation_id', $operation->id)
            ->assertJsonPath('incident.type', 'Cabina')
            ->assertJsonPath('incident.priority', 'Alta')
            ->assertJsonPath('incident.phase', 'En vuelo')
            ->assertJsonPath('incident.status', 'Escalada')
            ->assertJsonPath('incident.evidence', 'cabina-test.jpg')
            ->assertJsonPath('incident.action_taken', 'Escalado');

        $this->assertDatabaseHas('operation_timeline', [
            'operation_id' => $operation->id,
            'status' => 'incidencia',
            'title' => 'Cabina',
        ]);

        $this->assertDatabaseHas('operations', [
            'id' => $operation->id,
            'status' => 'incidencia',
            'crew_status' => 'crew_confirmed',
        ]);
    }

    public function test_crew_operation_incident_is_reflected_for_assigned_provider_and_syncs_admin_status(): void
    {
        $this->seed();

        $providerUser = Usuario::query()->where('email', 'proveedor@privateflights.test')->firstOrFail();
        $provider = Proveedor::query()->findOrFail($providerUser->provider_id);
        $aircraft = Aeronave::query()->where('provider_id', $provider->id)->firstOrFail();
        $client = Usuario::query()->where('email', 'cliente@privateflights.test')->firstOrFail();
        $crew = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMMX',
            'destination' => 'MMUN',
            'departure_datetime' => now()->addDays(2),
            'passengers' => 5,
            'trip_type' => 'one_way',
            'status' => 'matched',
            'workflow_status' => 'operador_asignado',
        ]);

        $operation = Operacion::query()->create([
            'flight_request_id' => $flightRequest->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'sobrecargo_user_id' => $crew->id,
            'status' => 'flight_confirmed',
            'crew_status' => 'crew_confirmed',
        ]);

        \App\Modelos\AsignacionSobrecargo::create([
            'operation_id' => $operation->id,
            'sobrecargo_user_id' => $crew->id,
            'status' => \App\Dominio\Sobrecargo\CrewAssignmentStatus::CONFIRMED,
            'assigned_at' => now()->subHour(),
            'accepted_at' => now()->subMinutes(30),
        ]);

        $crewToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $incidentResponse = $this->withToken($crewToken)
            ->postJson('/api/v1/crew-operation-incidents', [
                'crew_operation_id' => $operation->id,
                'crew_id' => $crew->id,
                'category' => 'cabina',
                'priority' => 'alta',
                'phase' => 'En vuelo',
                'description' => 'La cabina requiere coordinacion inmediata con el proveedor.',
            ])
            ->assertCreated()
            ->assertJsonPath('incident.crew_operation_id', $operation->id)
            ->assertJsonPath('incident.provider_id', $provider->id)
            ->assertJsonPath('incident.provider_name', $provider->commercial_name)
            ->assertJsonPath('incident.phase', 'En vuelo');

        $incidentId = $incidentResponse->json('incident.id');
        $providerTimelineId = $incidentResponse->json('incident.provider_timeline_id');

        $this->assertNotNull($providerTimelineId);

        $this->assertDatabaseHas('operation_timeline', [
            'id' => $providerTimelineId,
            'operation_id' => $operation->id,
            'status' => 'incidencia',
            'title' => 'Incidencia de sobrecargo · Cabina',
        ]);

        $providerToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'proveedor@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->withToken($providerToken)
            ->getJson('/api/v1/proveedor/incidencias')
            ->assertOk()
            ->assertJsonPath('incidents.data.0.operation_id', $operation->id)
            ->assertJsonPath('incidents.data.0.source', 'Sobrecargo')
            ->assertJsonPath('incidents.data.0.crew_name', $crew->name)
            ->assertJsonPath('incidents.data.0.provider_id', $provider->id);

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->withToken($adminToken)
            ->putJson("/api/v1/crew-operation-incidents/{$incidentId}", [
                'status' => 'resolved',
                'admin_response' => 'Se notifico al proveedor y ya quedo atendido.',
            ])
            ->assertOk()
            ->assertJsonPath('incident.status', 'resolved')
            ->assertJsonPath('incident.admin_response', 'Se notifico al proveedor y ya quedo atendido.');

        $this->assertDatabaseHas('crew_operation_incidents', [
            'id' => $incidentId,
            'status' => 'resolved',
            'admin_response' => 'Se notifico al proveedor y ya quedo atendido.',
        ]);

        $this->assertDatabaseHas('operation_timeline', [
            'id' => $providerTimelineId,
            'status' => 'cerrada',
        ]);

        $timelineDescription = DB::table('operation_timeline')->where('id', $providerTimelineId)->value('description');
        $this->assertStringContainsString('Estado: Resuelta', (string) $timelineDescription);
        $this->assertStringContainsString('Respuesta Admin: Se notifico al proveedor y ya quedo atendido.', (string) $timelineDescription);

        $this->withToken($providerToken)
            ->getJson('/api/v1/proveedor/incidencias')
            ->assertOk()
            ->assertJsonPath('incidents.data.0.status', 'Resuelta');
    }

    public function test_sobrecargo_availability_is_persisted_in_normalized_tables(): void
    {
        $this->seed();

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $availableStatus = CatalogoDisponibilidadEstatus::query()
            ->where('clave', 'DISPONIBLE')
            ->firstOrFail();

        $response = $this->withToken($token)
            ->postJson('/api/v1/sobrecargo/availability', [
                'from' => now()->addDays(2)->toDateString(),
                'to' => now()->addDays(3)->toDateString(),
                'estatus_id' => $availableStatus->id,
                'motivo' => 'Guardia activa',
                'comentario' => 'Disponible para asignacion.',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertCount(2, $response->json('availability'));

        $sobrecargo = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();

        $this->assertDatabaseHas('sobrecargo_disponibilidades', [
            'sobrecargo_id' => $sobrecargo->id,
            'estatus_id' => $availableStatus->id,
            'motivo' => 'Guardia activa',
        ]);

        $availabilityResponse = $this->withToken($token)
            ->getJson('/api/v1/sobrecargo/availability')
            ->assertOk();

        $availability = collect($availabilityResponse->json('availability'));
        $availableEntry = $availability->firstWhere('clave', 'DISPONIBLE');

        $this->assertNotNull($availableEntry);
        $this->assertSame('Disponible', $availableEntry['state'] ?? null);
    }

    public function test_sobrecargo_can_fetch_status_catalog_and_delete_availability_record(): void
    {
        $this->seed();

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->withToken($token)
            ->getJson('/api/v1/sobrecargo/availability/statuses')
            ->assertOk()
            ->assertJsonPath('statuses.0.clave', 'DISPONIBLE');

        $status = CatalogoDisponibilidadEstatus::query()
            ->where('clave', 'BLOQUEO_SOLICITADO')
            ->firstOrFail();

        $created = $this->withToken($token)
            ->postJson('/api/v1/sobrecargo/availability', [
                'fecha' => now()->addDays(5)->toDateString(),
                'status_key' => $status->clave,
                'notes' => 'Solicitud personal',
            ])
            ->assertCreated();

        $availabilityId = data_get($created->json('availability'), '0.id');

        $this->withToken($token)
            ->deleteJson("/api/v1/sobrecargo/availability/{$availabilityId}")
            ->assertOk()
            ->assertJsonPath('message', 'Disponibilidad eliminada correctamente.');

        $this->assertDatabaseMissing('sobrecargo_disponibilidades', [
            'id' => $availabilityId,
        ]);
    }

    public function test_sobrecargo_availability_range_fills_missing_days_as_por_confirmar(): void
    {
        $this->seed();

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $status = CatalogoDisponibilidadEstatus::query()->where('clave', 'DESCANSO')->firstOrFail();
        $targetDate = now()->addDays(2)->toDateString();

        $this->withToken($token)
            ->postJson('/api/v1/sobrecargo/availability', [
                'fecha' => $targetDate,
                'estatus_id' => $status->id,
            ])
            ->assertCreated();

        $this->withToken($token)
            ->getJson('/api/v1/sobrecargo/availability?from='.$targetDate.'&to='.now()->addDays(4)->toDateString())
            ->assertOk()
            ->assertJsonPath('availability.0.clave', 'DESCANSO')
            ->assertJsonPath('availability.1.clave', 'POR_CONFIRMAR')
            ->assertJsonPath('availability.2.clave', 'POR_CONFIRMAR');
    }

    public function test_sobrecargo_can_store_batch_days_payload(): void
    {
        $this->seed();

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'sobrecargo@redaviation.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $available = CatalogoDisponibilidadEstatus::query()->where('clave', 'DISPONIBLE')->firstOrFail();
        $rest = CatalogoDisponibilidadEstatus::query()->where('clave', 'DESCANSO')->firstOrFail();

        $this->withToken($token)
            ->postJson('/api/v1/sobrecargo/availability', [
                'dias' => [
                    [
                        'fecha' => now()->addDays(6)->toDateString(),
                        'estatus_id' => $available->id,
                        'comentario' => 'Guardia abierta',
                    ],
                    [
                        'fecha' => now()->addDays(7)->toDateString(),
                        'estatus_id' => $rest->id,
                        'comentario' => 'Descanso programado',
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'availability');
    }

    public function test_admin_can_manage_crew_availability_module(): void
    {
        $this->seed();

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $crew = Usuario::query()->where('email', 'sobrecargo@redaviation.test')->firstOrFail();
        $requestedStatus = CatalogoDisponibilidadEstatus::query()->where('clave', 'BLOQUEO_SOLICITADO')->firstOrFail();

        $createResponse = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/sobrecargos/disponibilidad', [
                'sobrecargo_id' => $crew->id,
                'fecha' => now()->addDays(8)->toDateString(),
                'estatus_id' => $requestedStatus->id,
                'comentario' => 'Bloqueo cargado por admin',
            ])
            ->assertCreated();

        $availabilityId = data_get($createResponse->json('availability'), '0.id');

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/sobrecargos/disponibilidad?from='.now()->addDays(8)->toDateString().'&to='.now()->addDays(9)->toDateString())
            ->assertOk()
            ->assertJsonPath('crew_members.0.availability.0.clave', 'BLOQUEO_SOLICITADO')
            ->assertJsonPath('crew_members.0.availability.1.clave', 'POR_CONFIRMAR');

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sobrecargos/disponibilidad/{$availabilityId}/aprobar-bloqueo", [
                'comentario' => 'Aprobado por operaciones',
            ])
            ->assertOk()
            ->assertJsonPath('availability.clave', 'BLOQUEO_APROBADO');

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sobrecargos/disponibilidad/{$availabilityId}/bitacora")
            ->assertOk()
            ->assertJsonCount(2, 'bitacora');
    }
}
