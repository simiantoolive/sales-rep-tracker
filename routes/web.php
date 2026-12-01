<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\SalesRepController;
use App\Http\Controllers\SalesRepDayController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/', [SalesRepController::class, 'index'])
        ->middleware('can:viewAny,App\Models\SalesRep')
        ->name('sales-reps.index');

    Route::get('/sales-reps/{salesRep}/day', SalesRepDayController::class)
        ->middleware('can:view,salesRep')
        ->name('sales-reps.day');
});
