<?php

namespace App\Console\Commands;

use App\Jobs\ProcessShiftDay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DispatchStaleShiftDays extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tracking:dispatch-processing';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Dispatch queued processing jobs for missing, outdated, or stale shift-day summaries';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $pending = DB::table('rep_day_revisions as r')
            ->leftJoin('rep_day_summaries as s', function ($join): void {
                $join->on('s.shift_id', '=', 'r.shift_id')
                    ->on('s.tracked_on', '=', 'r.tracked_on');
            })
            ->where(function ($query): void {
                $query->whereNull('s.id')
                    ->orWhereColumn('s.source_revision', '<', 'r.revision')
                    ->orWhere('s.is_stale', '=', true);
            })
            ->orderBy('r.tracked_on')
            ->orderBy('r.shift_id')
            ->get(['r.shift_id', 'r.tracked_on']);

        foreach ($pending as $item) {
            ProcessShiftDay::dispatch((int) $item->shift_id, (string) $item->tracked_on);
        }

        $this->info("Dispatched {$pending->count()} shift-day processing job(s).");

        return self::SUCCESS;
    }
}
