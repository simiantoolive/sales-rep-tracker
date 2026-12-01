<?php

namespace App\Jobs;

use App\Services\Tracking\RepDayProcessor;
use App\Services\Tracking\RepDayRevisions;
use App\Support\TrackingDay;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuilds the processed summary for one rep's business day.
 *
 * Deliberately NOT a unique job: a unique lock held while a rebuild runs (or
 * left behind by a failed dispatch) would silently drop the follow-up rebuild
 * needed after a concurrent upload. Duplicate jobs are instead cheap no-ops,
 * because the job exits early when the summary already matches the day's
 * current revision.
 */
class ProcessRepDay implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(
        public int $salesRepId,
        public string $date,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(RepDayProcessor $processor, RepDayRevisions $revisions): void
    {
        if ($revisions->freshSummary($this->salesRepId, $this->date) !== null) {
            return;
        }

        $processor->process($this->salesRepId, TrackingDay::parse($this->date));
    }
}
