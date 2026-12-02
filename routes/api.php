<?php

use App\Http\Controllers\Api\V1\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\LocationIngestController;
use App\Http\Controllers\Api\V1\ShiftController;
use App\Http\Controllers\Api\V1\StopReportController;
use App\Http\Controllers\Api\V1\ZoneVisitController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('auth/user', [AuthController::class, 'user'])->name('auth.user');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::post('shifts/start', [ShiftController::class, 'start'])->name('shifts.start');
        Route::post('shifts/end', [ShiftController::class, 'end'])->name('shifts.end');
        Route::post('shifts/{shift}/locations', LocationIngestController::class)
            ->middleware('throttle:location-uploads')
            ->name('shifts.locations.store');

        /*
         * Admin-only routes: enforced server-side via the "admin" gate.
         */
        Route::middleware('can:admin')->group(function () {
            Route::get('reps/{user}/stops', StopReportController::class)->name('reps.stops');
            Route::get('zones/visits', ZoneVisitController::class)->name('zones.visits');

            Route::prefix('admin')->name('admin.')->group(function () {
                Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
            });
        });
    });
});
