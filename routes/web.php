<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Reports\StopReportPageController;
use App\Http\Controllers\Reports\ZoneReportPageController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    if ($request->user()?->isAdmin()) {
        return redirect()->route('reports.stops');
    }

    return redirect()->route('login');
})->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::prefix('reports')->name('reports.')->middleware('can:admin')->group(function (): void {
        Route::get('/stops', StopReportPageController::class)->name('stops');
        Route::get('/zones', ZoneReportPageController::class)->name('zones');
    });
});
