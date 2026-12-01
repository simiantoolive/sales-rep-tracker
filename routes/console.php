<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tracking:process-day')
    ->dailyAt('00:30')
    ->timezone(config('tracking.timezone'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('tracking:rebuild-stale')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();
