<?php

namespace App\Jobs;

use App\Services\Tracking\RepDayProcessor;
use App\Support\TrackingDay;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuilds the processed summary for one rep's business day.
 */
class ProcessRepDay implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    public function __construct(
        public int $salesRepId,
        public string $date,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->salesRepId}:{$this->date}";
    }

    /**
     * Execute the job.
     */
    public function handle(RepDayProcessor $processor): void
    {
        $processor->process($this->salesRepId, TrackingDay::parse($this->date));
    }
}
