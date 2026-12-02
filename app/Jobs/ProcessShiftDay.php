<?php

namespace App\Jobs;

use App\Models\Shift;
use App\Services\Tracking\ShiftDayProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessShiftDay implements ShouldQueue
{
    use Queueable;

    /**
     * Maximum attempts before moving to `failed_jobs`.
     */
    public int $tries = 3;

    /**
     * Seconds to wait before retrying after a failure.
     *
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    /**
     * Maximum seconds a single job attempt may run.
     */
    public int $timeout = 120;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly int $shiftId,
        public readonly string $trackedOn,
    ) {}

    /**
     * Prevent concurrent processing of the same shift and business date while
     * allowing a follow-up job to be released rather than dropped.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("process-shift-day:{$this->shiftId}:{$this->trackedOn}"))
                ->releaseAfter(15)
                ->expireAfter(180),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(ShiftDayProcessor $processor): void
    {
        $shift = Shift::query()->find($this->shiftId);

        if ($shift === null) {
            return;
        }

        $processor->process($shift, $this->trackedOn);
    }

    /**
     * Handle a job failure after all retries are exhausted.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('Failed to process shift-day tracking summary.', [
            'shift_id' => $this->shiftId,
            'tracked_on' => $this->trackedOn,
            'error' => $exception?->getMessage(),
        ]);
    }
}
