<?php

namespace App\Proveedores;

use App\Modelos\Reserva;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\LocalFileEmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\StripeEmptyLegPaymentGateway;
use App\Servicios\Pagos\CharterStripeRefundGateway;
use App\Servicios\Pagos\StripeCharterRefundGateway;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use JsonException;

class ProveedorServicioAplicacion extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(EmptyLegPaymentGateway::class, function ($app): EmptyLegPaymentGateway {
            if (LocalFileEmptyLegPaymentGateway::enabledForCurrentTarget()) {
                return new LocalFileEmptyLegPaymentGateway(storage_path('app/private/empty-legs-8a1-payment-gateway.json'));
            }

            return $app->make(StripeEmptyLegPaymentGateway::class);
        });
        $this->app->bind(CharterStripeRefundGateway::class, StripeCharterRefundGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Storage::extend('charter_private', function ($app, array $config) {
            $driver = $config['storage_driver'] ?? null;

            if (! in_array($driver, ['local', 's3'], true)) {
                throw new \InvalidArgumentException('CHARTER_PRIVATE_STORAGE_DRIVER must be local or s3.');
            }

            if ($app->environment('production')) {
                if ($driver !== 's3') {
                    throw new \LogicException('Charter private documents require durable object storage in production.');
                }

                foreach (['bucket', 'key', 'secret'] as $required) {
                    if (trim((string) ($config[$required] ?? '')) === '') {
                        $environmentKey = match ($required) {
                            'bucket' => 'CHARTER_PRIVATE_S3_BUCKET',
                            'key' => 'CHARTER_PRIVATE_S3_ACCESS_KEY_ID',
                            'secret' => 'CHARTER_PRIVATE_S3_SECRET_ACCESS_KEY',
                        };
                        throw new \LogicException($environmentKey.' must be configured before Charter private documents can be accessed.');
                    }
                }
            }

            $filesystems = $app->make(FilesystemManager::class);
            if ($driver === 'local') {
                return $filesystems->createLocalDriver([
                    'driver' => 'local',
                    'root' => $config['root'],
                    'serve' => false,
                    'throw' => true,
                    'report' => true,
                ], 'charter_private');
            }

            $s3Config = $config;
            unset($s3Config['storage_driver'], $s3Config['serve']);
            $s3Config['driver'] = 's3';

            return $filesystems->createS3Driver($s3Config);
        });

        Route::bind('reservation', function ($value) {
            $normalizedValue = $this->normalizeReservationIdentifier($value);

            $reservation = Reserva::query()
                ->where('id', $normalizedValue)
                ->orWhere('flight_request_id', $normalizedValue)
                ->latest('id')
                ->first();

            if ($reservation) {
                return $reservation;
            }

            throw (new ModelNotFoundException)->setModel(Reserva::class, [$normalizedValue]);
        });
    }

    private function normalizeReservationIdentifier(mixed $value): string
    {
        if ($value instanceof Reserva) {
            return (string) $value->getKey();
        }

        if (is_array($value)) {
            return $this->normalizeReservationIdentifier(
                $value['id'] ?? $value['reservation_id'] ?? $value['flight_request_id'] ?? ''
            );
        }

        if (is_object($value)) {
            return $this->normalizeReservationIdentifier(
                $value->id ?? $value->reservation_id ?? $value->flight_request_id ?? ''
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
}
