<?php

namespace Tests\Unit;

use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegNotificationPresenter;
use Tests\TestCase;

class EmptyLegNotificationPresenterTest extends TestCase
{
    public function test_known_and_unknown_events_have_safe_spanish_presentations(): void
    {
        $recipient = new Usuario;
        $recipient->setAttribute('locale', 'es_MX');
        $presenter = app(EmptyLegNotificationPresenter::class);

        self::assertSame('Vuelo publicado', $presenter->present('empty_legs.publication.published', $recipient)['title']);
        self::assertSame('Reembolso pendiente de revisión', $presenter->present('empty_legs.refund.review_required', $recipient)['title']);
        self::assertSame('Actualización del vuelo', $presenter->present('empty_legs.future.internal_code', $recipient)['title']);
        self::assertStringNotContainsString('future.internal_code', $presenter->present('empty_legs.future.internal_code', $recipient)['message']);
    }
}
