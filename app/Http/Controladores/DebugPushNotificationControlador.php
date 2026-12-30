<?php

namespace App\Http\Controladores;

use App\Modelos\DispositivoUsuario;
use App\Servicios\Notificaciones\FirebaseCloudMessagingGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DebugPushNotificationControlador extends ControladorBase
{
    public function validatePayload(Request $request, FirebaseCloudMessagingGateway $firebase)
    {
        $this->authorizeDebugPush($request);
        $device = $this->testDevice($request);
        $data = $this->diagnosticData('payload_validation');

        return $this->ok([
            'diagnostic_mode' => 'payload_validation',
            'result' => $firebase->validateMessage($device, $this->notification(), $data),
        ]);
    }

    public function sendRemoteTest(Request $request, FirebaseCloudMessagingGateway $firebase)
    {
        $this->authorizeDebugPush($request);
        $device = $this->testDevice($request);
        $firebase->send($device, $this->notification(), $this->diagnosticData('remote_test'));

        return $this->ok([
            'diagnostic_mode' => 'remote_test',
            'result' => 'accepted_by_fcm',
        ]);
    }

    private function authorizeDebugPush(Request $request): void
    {
        $allowedUserIds = config('services.firebase.debug_push_user_ids', []);
        abort_unless(
            app()->environment(['local', 'development', 'testing'])
                && (bool) config('app.debug')
                && (bool) config('services.firebase.debug_push_enabled', false)
                && in_array((int) $request->user()?->id, $allowedUserIds, true),
            404,
        );
    }

    private function testDevice(Request $request): DispositivoUsuario
    {
        $input = $request->validate(['device_uuid' => ['required', 'string', 'max:128']]);

        return DispositivoUsuario::query()
            ->where('user_id', $request->user()->id)
            ->where('device_uuid', $input['device_uuid'])
            ->whereNotNull('push_token')
            ->where('push_token', '<>', '')
            ->firstOrFail();
    }

    private function notification(): array
    {
        return [
            'title' => 'Red Sky: prueba de notificaciones',
            'message' => 'Notificación remota de diagnóstico para esta instalación autorizada.',
        ];
    }

    private function diagnosticData(string $mode): array
    {
        return [
            'domain' => 'diagnostic',
            'event' => 'push.debug_test',
            'event_uuid' => (string) Str::uuid(),
            'diagnostic_mode' => $mode,
        ];
    }
}
