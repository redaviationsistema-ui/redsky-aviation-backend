<?php

namespace Tests\Unit;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegPublication;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegNotificationDispatcher;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use App\Servicios\EmptyLegs\EmptyLegDocuSignProfileResolver;
use App\Servicios\EmptyLegs\EmptyLegContractTestAuthorizationService;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Servicios\Notificaciones\FirebaseCloudMessagingGateway;
use App\Servicios\EmptyLegs\EmptyLegNotificationPresenter;
use Tests\TestCase;

class EmptyLegTestSideEffectIsolationTest extends TestCase
{
    public function test_test_booking_is_not_eligible_for_real_contract_pipeline(): void
    {
        $service = new EmptyLegContractService(
            $this->createMock(EmptyLegContractTemplateRegistry::class),
            $this->createMock(ContratoPdfServicio::class),
            $this->createMock(EmptyLegDocuSignProfileResolver::class),
            $this->createMock(EmptyLegContractTestAuthorizationService::class),
        );
        $booking = new EmptyLegBooking; $booking->is_test = true;
        self::assertFalse($service->allowsRealContract($booking));
        $booking->is_test = false;
        self::assertTrue($service->allowsRealContract($booking));
    }

    public function test_test_outbox_aggregate_is_suppressed_before_notification_channels(): void
    {
        $dispatcher = new EmptyLegNotificationDispatcher(
            $this->createMock(EmptyLegNotificationPresenter::class),
            $this->createMock(FirebaseCloudMessagingGateway::class),
        );
        $booking = new EmptyLegBooking; $booking->is_test = true;
        self::assertTrue($dispatcher->syntheticAggregate($booking, null));
        $publication = new EmptyLegPublication; $publication->is_test = true;
        self::assertTrue($dispatcher->syntheticAggregate(null, $publication));
        $liveBooking = new EmptyLegBooking; $liveBooking->is_test = false;
        $livePublication = new EmptyLegPublication; $livePublication->is_test = false;
        self::assertFalse($dispatcher->syntheticAggregate($liveBooking, $livePublication));
    }
}
