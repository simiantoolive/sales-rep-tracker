<?php

namespace App\Console\Commands;

use App\Services\Tracking\RepDayRebuildDispatcher;
use App\Services\Tracking\RepDayRevisions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tracking:rebuild-stale')]
#[Description('Queue rebuilds for every rep-day whose summary is missing (past days) or behind its latest upload')]
class RebuildStaleRepDays extends Command
{
    /**
     * Recovery sweep: catches rebuilds whose dispatch failed or was lost.
     */
    public function handle(RepDayRevisions $revisions, RepDayRebuildDispatcher $dispatcher): int
    {
        $repDays = $revisions->repDaysNeedingRebuild();
        $failed = 0;

        foreach ($repDays as $repDay) {
            if (! $dispatcher->dispatch($repDay['sales_rep_id'], $repDay['tracked_on'])) {
                $failed++;
            }
        }

        $this->components->info(sprintf('Queued %d rebuild(s).', count($repDays) - $failed));

        if ($failed > 0) {
            $this->components->error("{$failed} rebuild(s) could not be queued and will be retried on the next run.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
