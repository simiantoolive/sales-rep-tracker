<?php

use App\Http\Controllers\Api\V1\LocationIngestController;
use App\Http\Controllers\Api\V1\StopReportController;
use App\Http\Controllers\Api\V1\ZoneVisitController;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->middleware('auth:sanctum')->group(function (): void {
    /*
     * Devices: the rep is derived from the authenticated device token.
     */
    Route::post('locations', LocationIngestController::class)
        ->middleware(['abilities:'.Device::ABILITY_UPLOAD_LOCATIONS, 'throttle:device-uploads'])
        ->name('locations.store');

    /*
     * Managers: token ability plus SalesRepPolicy (own team only).
     */
    Route::middleware('abilities:'.User::ABILITY_READ_REPORTS)->group(function (): void {
        Route::get('sales-reps/{salesRep}/stops', StopReportController::class)
            ->middleware('can:view,salesRep')
            ->name('sales-reps.stops');

        Route::get('zones/visits', ZoneVisitController::class)
            ->middleware('can:viewAny,App\Models\SalesRep')
            ->name('zones.visits');
    });
});
