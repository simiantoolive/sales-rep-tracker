<?php

use App\Http\Controllers\SalesRepController;
use App\Http\Controllers\SalesRepDayController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SalesRepController::class, 'index'])->name('sales-reps.index');

Route::get('/sales-reps/{salesRep}/day', SalesRepDayController::class)->name('sales-reps.day');
