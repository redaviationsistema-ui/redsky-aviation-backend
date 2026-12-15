<?php

use App\Http\Controladores\AutenticacionControlador;
use App\Http\Controladores\DispositivoUsuarioControlador;
use App\Http\Controladores\OcrDocumentoControlador;
use App\Http\Intermediarios\EmptyLegLocalTraceIntermediario;
use Illuminate\Support\Facades\Route;

$emptyLegTrace = app()->environment('testing') && filter_var(env('EMPTY_LEG_8A3_TRACE', false), FILTER_VALIDATE_BOOL)
    ? [EmptyLegLocalTraceIntermediario::class]
    : [];

Route::prefix('auth')->group(function () use ($emptyLegTrace) {
    Route::post('/register', [AutenticacionControlador::class, 'register']);
    Route::post('/registration/identification', [AutenticacionControlador::class, 'storeRegistrationIdentification']);
    Route::post('/login', [AutenticacionControlador::class, 'login'])->middleware(array_merge(['throttle:auth.login'], $emptyLegTrace));
    Route::post('/ocr/scan-document', [OcrDocumentoControlador::class, 'scanDocument']);
    Route::post('/forgot-password', [AutenticacionControlador::class, 'forgotPassword'])->middleware('throttle:auth.password-reset');
    Route::post('/reset-password', [AutenticacionControlador::class, 'resetPassword'])->middleware('throttle:auth.password-reset-confirm');
    Route::get('/password/reset/{token}', [AutenticacionControlador::class, 'showResetPassword'])
        ->middleware('throttle:auth.password-reset-confirm');
    Route::get('/email/verify/{id}/{hash}', [AutenticacionControlador::class, 'verifyEmail'])
        ->middleware(['signed', 'throttle:auth.email-verification'])
        ->name('verification.verify');

    Route::middleware(array_merge(['auth.token'], $emptyLegTrace))->group(function () {
        Route::post('/devices', [DispositivoUsuarioControlador::class, 'store']);
        Route::put('/devices/{deviceUuid}', [DispositivoUsuarioControlador::class, 'update']);
        Route::delete('/devices/{deviceUuid}', [DispositivoUsuarioControlador::class, 'destroy']);
        Route::post('/logout', [AutenticacionControlador::class, 'logout']);
        Route::get('/me', [AutenticacionControlador::class, 'me']);
        Route::get('/redirect-dashboard', [AutenticacionControlador::class, 'redirectDashboard']);
        Route::post('/verify-email', [AutenticacionControlador::class, 'sendEmailVerificationNotification'])
            ->middleware('throttle:auth.email-verification-notification');
    });
});
