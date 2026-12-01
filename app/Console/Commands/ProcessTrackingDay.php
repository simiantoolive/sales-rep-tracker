<?php

namespace App\Console\Commands;

use App\Services\Tracking\RepDayProcessor;
use App\Services\Tracking\TrackLoader;
use App\Support\TrackingDay;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('tracking:process-day {date? : Business day as Y-m-d (defaults to yesterday)} {--rep=* : Limit to specific sales rep IDs}')]
#[Description('Compress raw pings for a business day into stops, moves and encoded tracks')]
class ProcessTrackingDay extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TrackLoader $trackLoader, RepDayProcessor $processor): int
    {
        $date = $this->argument('date') ?? TrackingDay::today()->subDay()->toDateString();

        if (Validator::make(['date' => $date], ['date' => ['date_format:Y-m-d']])->fails()) {
            $this->components->error('The date must be in Y-m-d format.');

            return self::FAILURE;
        }

        $day = TrackingDay::parse($date);
        $requestedRepIds = array_map('intval', $this->option('rep'));
        $repIds = $requestedRepIds !== [] ? $requestedRepIds : $trackLoader->repIdsActiveOn($day);

        if ($repIds === []) {
            $this->components->info("No pings recorded on {$date}.");

            return self::SUCCESS;
        }

        foreach ($repIds as $repId) {
            $this->components->task("Rep #{$repId} on {$date}", function () use ($processor, $repId, $day): void {
                $processor->process($repId, $day);
            });
        }

        return self::SUCCESS;
    }
}
