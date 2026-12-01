<?php

use App\Http\Controllers\Api\V1\LocationIngestController;
use App\Http\Controllers\Api\V1\StopReportController;
use App\Http\Controllers\Api\V1\ZoneVisitController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::post('sales-reps/{salesRep}/locations', LocationIngestController::class)
        ->name('sales-reps.locations.store');

    Route::get('sales-reps/{salesRep}/stops', StopReportController::class)
        ->name('sales-reps.stops');

    Route::get('zones/visits', ZoneVisitController::class)
        ->name('zones.visits');
});
