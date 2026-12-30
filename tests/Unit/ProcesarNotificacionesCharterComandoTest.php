<?php

namespace Tests\Unit;

use App\Consola\Comandos\ProcesarNotificacionesCharterComando;
use App\Servicios\Notificaciones\CharterPushNotificationDispatcher;
use Illuminate\Console\Command;
use Mockery;
use Tests\TestCase;

class ProcesarNotificacionesCharterComandoTest extends TestCase
{
    public function test_command_reports_terminal_delivery_failures_to_render(): void
    {
        $dispatcher = Mockery::mock(CharterPushNotificationDispatcher::class);
        $dispatcher->shouldReceive('processBatch')->once()->with(100)->andReturn([
            'processed' => 1,
            'sent' => 0,
            'pending' => 0,
            'failed' => 1,
            'skipped' => 0,
        ]);
        $this->app->instance(CharterPushNotificationDispatcher::class, $dispatcher);

        $this->artisan('skygroup:process-charter-notifications --limit=100')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_command_succeeds_when_there_are_no_delivery_failures(): void
    {
        $dispatcher = Mockery::mock(CharterPushNotificationDispatcher::class);
        $dispatcher->shouldReceive('processBatch')->once()->with(100)->andReturn([
            'processed' => 1,
            'sent' => 1,
            'pending' => 0,
            'failed' => 0,
            'skipped' => 0,
        ]);
        $this->app->instance(CharterPushNotificationDispatcher::class, $dispatcher);

        $this->artisan('skygroup:process-charter-notifications --limit=100')
            ->assertExitCode(Command::SUCCESS);
    }
}
