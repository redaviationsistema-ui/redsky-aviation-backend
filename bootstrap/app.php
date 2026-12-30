<?php

use App\Consola\Comandos\BillingHealthComando;
use App\Consola\Comandos\BootstrapFinancialPermissionsAdminCommand;
use App\Consola\Comandos\BillingReconcileComando;
use App\Consola\Comandos\CrearOperacionSmokeSobrecargoComando;
use App\Consola\Comandos\DetectarRecordatoriosEmptyLegComando;
use App\Consola\Comandos\EliminarOperacionSmokeSobrecargoComando;
use App\Consola\Comandos\EnviarRecordatoriosOperativosSobrecargoComando;
use App\Consola\Comandos\ExpirarAccesosClientesComando;
use App\Consola\Comandos\ExpirarAircraftHoldsComando;
use App\Consola\Comandos\ExpirarCotizacionesComando;
use App\Consola\Comandos\ExpirarDemosComando;
use App\Consola\Comandos\ExpirarEmptyLegBookingsComando;
use App\Consola\Comandos\ExpirarSuscripcionesAeronavesComando;
use App\Consola\Comandos\ExpirarSuscripcionesComando;
use App\Consola\Comandos\LiberarPagosProveedorComando;
use App\Consola\Comandos\MigrarAlmacenamientoIdentidadComando;
use App\Consola\Comandos\NormalizarDatosLegacySobrecargoComando;
use App\Consola\Comandos\PerfilarFlotaAeronavesAdminComando;
use App\Consola\Comandos\PrepararEmptyLegs8a1FixturesComando;
use App\Consola\Comandos\PrepararEmptyLegsA1FixturesComando;
use App\Consola\Comandos\PrepararIntegracionEmptyLegsComando;
use App\Consola\Comandos\ProcesarEventosEmptyLegComando;
use App\Consola\Comandos\ProcesarContratosAutomaticosEmptyLegComando;
use App\Consola\Comandos\VerificarDocuSignTestEmptyLegComando;
use App\Consola\Comandos\ReintentarDevolucionesEmptyLegComando;
use App\Consola\Comandos\ProcesarNotificacionesCharterComando;
use App\Http\Intermediarios\ApiResponsePrivacy;
use App\Http\Intermediarios\AsegurarAccesoPremium;
use App\Http\Intermediarios\AuditoriaIntermediario;
use App\Http\Intermediarios\CorsIntermediario;
use App\Http\Intermediarios\FiltroAntiBrokerIntermediario;
use App\Http\Intermediarios\ForzarRespuestaJson;
use App\Http\Intermediarios\RequireEmptyLegFinancialPermission;
use App\Http\Intermediarios\RolIntermediario;
use App\Http\Intermediarios\TokenApiIntermediario;
use App\Http\Intermediarios\VerificarAccesoActivo;
use App\Http\Intermediarios\VerificarDemo;
use App\Http\Intermediarios\VerificarLimitePlanIntermediario;
use App\Http\Intermediarios\VerificarProveedorAprobado;
use App\Http\Intermediarios\VerificarProveedorEmptyLeg;
use App\Http\Intermediarios\VerificarSuscripcion;
use App\Servicios\EmptyLegs\EmptyLegAircraftProtection;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (! function_exists('agregarCabecerasCorsApi')) {
    function agregarCabecerasCorsApi(Request $request, JsonResponse $response): JsonResponse
    {
        if (! $request->is('api/*')) {
            return $response;
        }

        $origin = trim((string) $request->headers->get('Origin', ''));
        $allowedOrigins = collect(explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')))
            ->map(fn ($item) => trim($item))
            ->filter()
            ->values();

        if ($allowedOrigins->isEmpty()) {
            $allowedOrigins = collect([
                'http://localhost:5173',
                'http://127.0.0.1:5173',
                'https://redskyg.com',
                'https://www.redskyg.com',
                rtrim((string) env('APP_URL', ''), '/'),
            ])->filter()->values();
        }

        if ($origin !== '' && $allowedOrigins->contains($origin)) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->remove('Access-Control-Allow-Credentials');
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, Accept, Idempotency-Key');
            $response->headers->set('Vary', 'Origin');
        }

        return $response;
    }
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            RateLimiter::for('auth.login', function (Request $request) {
                return Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip());
            });

            RateLimiter::for('auth.password-reset', function (Request $request) {
                return Limit::perMinute(3)->by(strtolower((string) $request->input('email')).'|'.$request->ip());
            });

            RateLimiter::for('auth.password-reset-confirm', function (Request $request) {
                return Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip());
            });

            RateLimiter::for('auth.email-verification', function (Request $request) {
                return Limit::perMinute(6)->by((string) $request->ip());
            });

            RateLimiter::for('auth.email-verification-notification', function (Request $request) {
                return Limit::perMinute(3)->by((string) ($request->user()?->id ?: $request->ip()));
            });
        },
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['auth.token']]
    )
    ->withCommands([
        BootstrapFinancialPermissionsAdminCommand::class,
        ExpirarCotizacionesComando::class,
        ExpirarDemosComando::class,
        ExpirarAircraftHoldsComando::class,
        ExpirarEmptyLegBookingsComando::class,
        PrepararIntegracionEmptyLegsComando::class,
        PrepararEmptyLegs8a1FixturesComando::class,
        PrepararEmptyLegsA1FixturesComando::class,
        ReintentarDevolucionesEmptyLegComando::class,
        ProcesarEventosEmptyLegComando::class,
        ProcesarNotificacionesCharterComando::class,
        ProcesarContratosAutomaticosEmptyLegComando::class,
        VerificarDocuSignTestEmptyLegComando::class,
        DetectarRecordatoriosEmptyLegComando::class,
        ExpirarSuscripcionesAeronavesComando::class,
        ExpirarSuscripcionesComando::class,
        LiberarPagosProveedorComando::class,
        PerfilarFlotaAeronavesAdminComando::class,
        NormalizarDatosLegacySobrecargoComando::class,
        MigrarAlmacenamientoIdentidadComando::class,
        CrearOperacionSmokeSobrecargoComando::class,
        EliminarOperacionSmokeSobrecargoComando::class,
        EnviarRecordatoriosOperativosSobrecargoComando::class,
        ExpirarAccesosClientesComando::class,
        BillingHealthComando::class,
        BillingReconcileComando::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(ApiResponsePrivacy::class);
        $middleware->append(CorsIntermediario::class);
        // CorsIntermediario is the single CORS policy for API responses. Laravel's
        // default HandleCors otherwise short-circuits OPTIONS before our allowlist.
        $middleware->remove(\Illuminate\Http\Middleware\HandleCors::class);

        $middleware->alias([
            'empty-leg.financial-admin' => RequireEmptyLegFinancialPermission::class,
            'financial.permission' => \App\Http\Intermediarios\RequirePersistedFinancialPermission::class,
            'provider.admin.permission' => \App\Http\Intermediarios\RequireProviderAdminPermission::class,
            'charter.financial-admin' => \App\Http\Intermediarios\RequireCharterFinancialPermission::class,
            'auth.token' => TokenApiIntermediario::class,
            'audit.log' => AuditoriaIntermediario::class,
            'check.active.access' => VerificarAccesoActivo::class,
            'check.demo' => VerificarDemo::class,
            'check.provider.approved' => VerificarProveedorAprobado::class,
            'check.subscription' => VerificarSuscripcion::class,
            'force.json' => ForzarRespuestaJson::class,
            'role' => RolIntermediario::class,
            'premium' => AsegurarAccesoPremium::class,
            'anti_broker.filter' => FiltroAntiBrokerIntermediario::class,
            'operator.verified' => VerificarProveedorAprobado::class,
            'operator.empty-leg-provider' => VerificarProveedorEmptyLeg::class,
            'plan.limit' => VerificarLimitePlanIntermediario::class,
            'subscription.active' => VerificarAccesoActivo::class,
            'trial.active' => VerificarDemo::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportWhen(EmptyLegAircraftProtection::isConflict(...));
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return agregarCabecerasCorsApi($request, response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401));
            }

            return null;
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            if (EmptyLegAircraftProtection::isConflict($exception)) {
                return agregarCabecerasCorsApi($request, response()->json([
                    'success' => false,
                    'code' => EmptyLegAircraftProtection::CONFLICT,
                    'message' => 'La aeronave tiene una ventana protegida incompatible.',
                ], 409));
            }

            if ($exception instanceof ValidationException) {
                return agregarCabecerasCorsApi($request, response()->json([
                    'success' => false,
                    'message' => 'Datos invalidos.',
                    'errors' => $exception->errors(),
                ], $exception->status));
            }

            $status = $exception instanceof HttpExceptionInterface
                ? $exception->getStatusCode()
                : 500;

            $evidenceUpload = $status >= 500
                && $request->isMethod('POST')
                && $request->is('api/v1/sobrecargo/operations/*/checklists/*/items/*/evidence');
            // Exception reporting retains technical details in logs, never in API responses.
            $message = $status >= 500
                ? ($evidenceUpload ? 'No fue posible guardar la evidencia.' : 'Error interno del servidor.')
                : (trim($exception->getMessage()) ?: 'No se pudo procesar la solicitud.');

            return agregarCabecerasCorsApi($request, response()->json([
                'success' => false,
                'code' => $evidenceUpload ? 'EVIDENCE_UPLOAD_FAILED' : match ($status) {
                    401 => 'UNAUTHENTICATED',
                    403 => 'FORBIDDEN',
                    404 => 'RESOURCE_NOT_FOUND',
                    409 => 'CONFLICT',
                    422 => 'VALIDATION_ERROR',
                    default => $status >= 500 ? 'INTERNAL_ERROR' : 'REQUEST_ERROR',
                },
                'message' => $message,
                ...($evidenceUpload ? ['retriable' => true] : []),
            ], $status));
        });
    })->create();
