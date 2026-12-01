<?php

namespace App\Services\Tracking;

use App\Jobs\ProcessRepDay;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Queues rep-day rebuilds without ever failing the caller.
 *
 * Dispatch happens after the data is committed. If the queue is unavailable
 * the failure is reported and swallowed: the day stays marked as outdated
 * (its revision is ahead of its summary), reports keep reading raw pings,
 * and the scheduled `tracking:rebuild-stale` sweep re-dispatches it later.
 */
final class RepDayRebuildDispatcher
{
    public function dispatch(int $salesRepId, string $date): bool
    {
        try {
            Bus::dispatch(new ProcessRepDay($salesRepId, $date));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
