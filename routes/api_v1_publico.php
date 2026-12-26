<?php

use App\Http\Controladores\AeronaveControlador;
use App\Http\Controladores\AeropuertoBusquedaControlador;
use App\Http\Controladores\AutenticacionControlador;
use App\Http\Controladores\BiometricControlador;
use App\Http\Controladores\DocuSignWebhookControlador;
use App\Http\Controladores\PlanControlador;
use App\Modelos\Aeropuerto;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->group(function () {
    Route::get('/plans', [PlanControlador::class, 'index']);
    Route::get('/airports/search', AeropuertoBusquedaControlador::class);
    Route::get('/airports', fn () => response()->json([
        'success' => true,
        'airports' => Aeropuerto::where('status', 'active')->orderBy('icao')->get(),
    ]));
    Route::get('/timezones', fn () => response()->json([
        'success' => true,
        'timezones' => array_values(array_filter(
            \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),
            fn (string $timezone): bool => ! str_starts_with($timezone, 'Etc/GMT')
                && ! in_array($timezone, ['UTC', 'GMT', 'UCT', 'Universal', 'Zulu'], true),
        )),
        'source' => 'IANA / PHP DateTimeZone',
    ]));
    Route::get('/aircraft-preview', [AeronaveControlador::class, 'preview']);
    Route::post('/biometric/detect-face', [BiometricControlador::class, 'detectFace']);
    Route::get('/biometric/selfies/{user}', [BiometricControlador::class, 'showStoredSelfie'])
        ->middleware('signed:relative')
        ->name('public.biometric-selfies.show');
    Route::get('/identity/ine/{user}/{side}', [BiometricControlador::class, 'showStoredIdentityDocument'])
        ->middleware('signed:relative')
        ->whereIn('side', ['front', 'back'])
        ->name('public.identity-documents.show');
    Route::post('/docusign/webhook', [DocuSignWebhookControlador::class, 'handle']);
});

// Empty Legs DocuSign Connect endpoints use independent HMAC secrets and persisted booking scope.
Route::post('/empty-legs/docusign/test/webhook', [DocuSignWebhookControlador::class, 'emptyLegWebhook'])
    ->defaults('scope', 'test');
Route::post('/empty-legs/docusign/live/webhook', [DocuSignWebhookControlador::class, 'emptyLegWebhook'])
    ->defaults('scope', 'live');

Route::get('/airports/search', AeropuertoBusquedaControlador::class);
Route::post('/crew/register', [AutenticacionControlador::class, 'registerCrew']);
Route::post('/provider/register', [AutenticacionControlador::class, 'register']);
