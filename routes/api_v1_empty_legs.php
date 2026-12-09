<?php

use App\Http\Controladores\EmptyLegBookingControlador;
use App\Http\Controladores\EmptyLegControlador;
use Illuminate\Support\Facades\Route;

Route::prefix('operator/empty-legs')->middleware(['auth.token', 'role:provider', 'operator.verified'])->group(function () {
    Route::get('/', [EmptyLegControlador::class, 'providerIndex']);
    Route::post('/', [EmptyLegControlador::class, 'store']);
    Route::get('/{leg}', [EmptyLegControlador::class, 'providerShow'])->whereNumber('leg');
    Route::get('/{leg}/bookings', [EmptyLegBookingControlador::class, 'providerIndex'])->whereNumber('leg');
    Route::patch('/{leg}', [EmptyLegControlador::class, 'update'])->whereNumber('leg');
    Route::post('/{leg}/{action}', [EmptyLegControlador::class, 'transition'])
        ->whereNumber('leg')->whereIn('action', ['publish', 'pause', 'cancel']);
});

Route::prefix('client/empty-legs')->middleware(['auth.token', 'role:client'])->group(function () {
    Route::get('/', [EmptyLegControlador::class, 'clientIndex']);
    Route::get('/{leg}', [EmptyLegControlador::class, 'clientShow'])->whereNumber('leg');
    Route::post('/{leg}/bookings', [EmptyLegBookingControlador::class, 'store'])
        ->whereNumber('leg')->middleware('throttle:12,1');
});

Route::prefix('admin/empty-legs')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/', [EmptyLegControlador::class, 'adminIndex']);
    Route::get('/{leg}', [EmptyLegControlador::class, 'adminShow'])->whereNumber('leg');
});

Route::prefix('client/empty-leg-bookings')->middleware(['auth.token', 'role:client'])->group(function () {
    Route::get('/', [EmptyLegBookingControlador::class, 'clientIndex']);
    Route::get('/{booking}', [EmptyLegBookingControlador::class, 'clientShow'])->whereNumber('booking');
    Route::put('/{booking}/passengers', [EmptyLegBookingControlador::class, 'passengers'])->whereNumber('booking');
    Route::post('/{booking}/cancel', [EmptyLegBookingControlador::class, 'cancel'])->whereNumber('booking');
});

Route::get('/operator/empty-leg-bookings/{booking}', [EmptyLegBookingControlador::class, 'providerShow'])
    ->middleware(['auth.token', 'role:provider', 'operator.verified'])->whereNumber('booking');

Route::prefix('admin/empty-leg-bookings')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/', [EmptyLegBookingControlador::class, 'adminIndex']);
    Route::get('/{booking}', [EmptyLegBookingControlador::class, 'adminShow'])->whereNumber('booking');
});
