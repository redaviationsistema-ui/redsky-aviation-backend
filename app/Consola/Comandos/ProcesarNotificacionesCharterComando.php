<?php

namespace App\Consola\Comandos;

use App\Servicios\Notificaciones\CharterPushNotificationDispatcher;
use Illuminate\Console\Command;

class ProcesarNotificacionesCharterComando extends Command
{
    protected $signature = 'skygroup:process-charter-notifications {--limit=100}';

    protected $description = 'Procesa el outbox de notificaciones Push Chárter.';

    public function handle(CharterPushNotificationDispatcher $dispatcher): int
    {
        $counts = $dispatcher->processBatch((int) $this->option('limit'));
        $this->info('Charter notifications: '.json_encode($counts, JSON_UNESCAPED_UNICODE));

        return ($counts['failed'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
