<?php

use App\Http\Controladores\AeronaveControlador;
use App\Http\Controladores\AutenticacionControlador;
use App\Http\Controladores\BiometricControlador;
use App\Http\Controladores\CharterFinancialSummaryClientControlador;
use App\Http\Controladores\CotizacionControlador;
use App\Http\Controladores\DebugPushNotificationControlador;
use App\Http\Controladores\DemoControlador;
use App\Http\Controladores\LegacyClientRoutesControlador;
use App\Http\Controladores\MetodoPagoControlador;
use App\Http\Controladores\NotificacionControlador;
use App\Http\Controladores\PagoControlador;
use App\Http\Controladores\RedAviation\FlightMembershipControlador;
use App\Http\Controladores\ReservaControlador;
use App\Http\Controladores\SolicitudVueloControlador;
use App\Http\Controladores\StripePagoControlador;
use App\Http\Controladores\SuscripcionControlador;
use Illuminate\Support\Facades\Route;

Route::prefix('cliente')->middleware(['auth.token', 'role:client,admin'])->group(function () {
    Route::get('/dashboard', [SuscripcionControlador::class, 'status']);
    Route::get('/perfil', [AutenticacionControlador::class, 'me']);
    Route::put('/perfil', [AutenticacionControlador::class, 'updatePerfil']);
    Route::post('/debug/push/validate', [DebugPushNotificationControlador::class, 'validatePayload']);
    Route::post('/debug/push/remote-test', [DebugPushNotificationControlador::class, 'sendRemoteTest'])
        ->middleware('throttle:3,1');
    Route::post('/biometric/detect-face', [BiometricControlador::class, 'detectFace']);

    Route::post('/demo/activar', [DemoControlador::class, 'activate']);
    Route::get('/demo/estado', [SuscripcionControlador::class, 'status']);

    Route::get('/suscripcion/estado', [SuscripcionControlador::class, 'status']);
    Route::post('/suscripcion/contratar', [SuscripcionControlador::class, 'subscribe']);
    Route::post('/suscripcion/cancelar', [SuscripcionControlador::class, 'cancel']);

    Route::post('/buscar-vuelo', [AeronaveControlador::class, 'search']);
    Route::get('/solicitudes', [LegacyClientRoutesControlador::class, 'retired']);
    Route::post('/solicitudes', [LegacyClientRoutesControlador::class, 'retired']);
    Route::get('/solicitudes/{flightRequest}', [LegacyClientRoutesControlador::class, 'retired']);

    Route::get('/cotizaciones', [CotizacionControlador::class, 'index']);
    Route::get('/cotizaciones/{quote}', [CotizacionControlador::class, 'show']);
    Route::post('/cotizaciones/{quote}/aceptar', [CotizacionControlador::class, 'accept']);
    Route::post('/cotizaciones/{quote}/rechazar', [CotizacionControlador::class, 'reject']);
    Route::post('/cotizaciones/{quote}/aircraft-hold', [CotizacionControlador::class, 'createAircraftHold']);
    Route::get('/cotizaciones/{quote}/aircraft-hold', [CotizacionControlador::class, 'showAircraftHold']);
    Route::delete('/cotizaciones/{quote}/aircraft-hold', [CotizacionControlador::class, 'releaseAircraftHold']);

    Route::get('/reservas', [ReservaControlador::class, 'index']);
    Route::get('/reservas/{reservation}', [ReservaControlador::class, 'show']);
    Route::get('/reservas/{reservation}/payment-availability', [ReservaControlador::class, 'paymentAvailability']);
    Route::get('/reservas/{reservation}/payment-authorization', [ReservaControlador::class, 'paymentAuthorization']);
    Route::get('/reservas/{reservation}/financial-summary', [CharterFinancialSummaryClientControlador::class, 'show']);
    Route::get('/reservas/{reservation}/autorizacion-pago', [ReservaControlador::class, 'paymentAuthorization']);
    Route::get('/reservas/{reservation}/operacion', [ReservaControlador::class, 'operation']);
    Route::post('/reservas', [ReservaControlador::class, 'store'])->middleware('premium');
    Route::get('/reservas/{reservation}/contrato', [ReservaControlador::class, 'showContract']);
    Route::get('/reservas/{reservation}/contrato/pdf', [ReservaControlador::class, 'downloadContractPdf']);
    Route::post('/reservas/{reservation}/contrato/generar', [ReservaControlador::class, 'generateContract']);
    Route::post('/reservas/{reservation}/contrato/docusign', [ReservaControlador::class, 'startEmbeddedSigning']);
    Route::post('/reservas/{reservation}/contrato/firmar', [ReservaControlador::class, 'signContract']);
    Route::get('/solicitudes/{reservation}/contrato', [ReservaControlador::class, 'contractAliasRetired']);
    Route::get('/solicitudes/{reservation}/payment-availability', [ReservaControlador::class, 'contractAliasRetired']);
    Route::get('/solicitudes/{reservation}/contrato/pdf', [ReservaControlador::class, 'contractAliasRetired']);
    Route::post('/solicitudes/{reservation}/contrato/generar', [ReservaControlador::class, 'contractAliasRetired']);
    Route::post('/solicitudes/{reservation}/contrato/docusign', [ReservaControlador::class, 'contractAliasRetired']);
    Route::post('/solicitudes/{reservation}/contrato/firmar', [ReservaControlador::class, 'contractAliasRetired']);
    Route::get('/contratos/{contract}/estado', [ReservaControlador::class, 'showContractStatusById'])
        ->name('cliente.contratos.estado');
    Route::get('/contratos/{contract}/pdf-firmado', [ReservaControlador::class, 'downloadSignedContractPdf'])
        ->name('cliente.contratos.pdf-firmado');
    Route::post('/reservas/{reservation}/calificar', [ReservaControlador::class, 'rateService']);
    Route::post('/reservas/{reservation}/pagar', [PagoControlador::class, 'storeReservaPago']);
    Route::post('/reservas/{reservation}/pago/confirmar', [StripePagoControlador::class, 'confirmReservationPayment']);
    Route::post('/stripe/payment-intent/confirm', [StripePagoControlador::class, 'confirmFlightRequestPayment']);
    Route::post('/reservas/{reservation}/reintentar-pago', [PagoControlador::class, 'retryReservaPago']);
    Route::post('/reservas/{reservation}/cancel', [ReservaControlador::class, 'cancel']);
    Route::post('/stripe/checkout/create', [StripePagoControlador::class, 'createCheckout']);
    Route::get('/stripe/checkout/success', [StripePagoControlador::class, 'success']);
    Route::get('/stripe/checkout/cancel', [StripePagoControlador::class, 'cancel']);
    Route::post('/stripe/payment-intent', [StripePagoControlador::class, 'createPaymentIntent']);
    Route::post('/stripe/wire-intent', [StripePagoControlador::class, 'createWireIntent']);

    Route::get('/pagos', [PagoControlador::class, 'index']);
    Route::get('/historial', [SolicitudVueloControlador::class, 'history']);
    Route::get('/notificaciones', [NotificacionControlador::class, 'index']);
    Route::get('/notificaciones/unread-count', [NotificacionControlador::class, 'unreadCount']);
    Route::patch('/notificaciones/read-all', [NotificacionControlador::class, 'markAllAsRead']);
    Route::post('/notificaciones/{notification}/read', [NotificacionControlador::class, 'markAsRead']);
    Route::put('/notificaciones/{notification}/leer', [NotificacionControlador::class, 'markAsRead']);

    Route::apiResource('metodos-pago', MetodoPagoControlador::class)
        ->parameters(['metodos-pago' => 'paymentMethod'])
        ->only(['index', 'store', 'destroy']);
});

Route::prefix('flight-membership')->middleware(['auth.token', 'role:client,admin'])->group(function () {
    Route::get('/plans', [FlightMembershipControlador::class, 'plans']);
    Route::post('/checkout', [FlightMembershipControlador::class, 'checkout']);
    Route::get('/current', [FlightMembershipControlador::class, 'current']);
    Route::get('/history', [FlightMembershipControlador::class, 'history']);
    Route::get('/quotes/{quote}/preview', [FlightMembershipControlador::class, 'quotePreview']);
});

Route::prefix('stripe')->middleware(['auth.token', 'role:client,admin'])->group(function () {
    Route::post('/payment-intent/confirm', [StripePagoControlador::class, 'confirmFlightRequestPayment']);
    Route::post('/checkout/create', [StripePagoControlador::class, 'createCheckout']);
    Route::post('/payment-intent', [StripePagoControlador::class, 'createPaymentIntent']);
    Route::post('/wire-intent', [StripePagoControlador::class, 'createWireIntent']);
});
