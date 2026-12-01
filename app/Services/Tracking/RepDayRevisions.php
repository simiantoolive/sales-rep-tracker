<?php

namespace App\Services\Tracking;

use App\Models\RepDayRevision;
use App\Models\RepDaySummary;
use App\Support\TrackingDay;
use Illuminate\Support\Facades\DB;

/**
 * Per rep-day revision counter that coordinates ingestion and processing.
 *
 * - Ingestion bumps the revision of every affected day in the same
 *   transaction that stores the pings.
 * - The processor reads the revision BEFORE reading pings and stamps the
 *   summary with it ("source_revision").
 * - A summary is fresh only while its source_revision equals the current
 *   revision. Any upload committed after the processor's revision read bumps
 *   the revision, so a summary that might have missed it is never trusted.
 */
final class RepDayRevisions
{
    public function current(int $salesRepId, string $date): int
    {
        return (int) RepDayRevision::query()
            ->where('sales_rep_id', $salesRepId)
            ->where('tracked_on', $date)
            ->value('revision');
    }

    /**
     * Must run inside the transaction that stores the pings.
     *
     * @param  list<string>  $dates
     */
    public function bump(int $salesRepId, array $dates): void
    {
        if ($dates === []) {
            return;
        }

        sort($dates);
        $now = now();

        RepDayRevision::query()->insertOrIgnore(array_map(fn (string $date): array => [
            'sales_rep_id' => $salesRepId,
            'tracked_on' => $date,
            'revision' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $dates));

        RepDayRevision::query()
            ->where('sales_rep_id', $salesRepId)
            ->whereIn('tracked_on', $dates)
            ->update([
                'revision' => DB::raw('revision + 1'),
                'updated_at' => $now,
            ]);
    }

    public function freshSummary(int $salesRepId, string $date): ?RepDaySummary
    {
        $summary = RepDaySummary::query()
            ->where('sales_rep_id', $salesRepId)
            ->where('tracked_on', $date)
            ->first();

        if ($summary === null || $summary->source_revision !== $this->current($salesRepId, $date)) {
            return null;
        }

        return $summary;
    }

    /**
     * Whether a day needs a (re)build: a summary exists but is outdated, or the
     * day is in the past and has never been summarised. Today without a summary
     * is always computed live and needs no build.
     */
    public function needsRebuild(int $salesRepId, string $date): bool
    {
        $summary = RepDaySummary::query()
            ->where('sales_rep_id', $salesRepId)
            ->where('tracked_on', $date)
            ->first(['source_revision']);

        if ($summary === null) {
            return $date < TrackingDay::today()->toDateString();
        }

        return $summary->source_revision !== $this->current($salesRepId, $date);
    }

    /**
     * All rep-days that need a (re)build, oldest first.
     *
     * @return list<array{sales_rep_id: int, tracked_on: string}>
     */
    public function repDaysNeedingRebuild(): array
    {
        $today = TrackingDay::today()->toDateString();

        return RepDayRevision::query()
            ->leftJoin('rep_day_summaries', function ($join): void {
                $join->on('rep_day_summaries.sales_rep_id', '=', 'rep_day_revisions.sales_rep_id')
                    ->on('rep_day_summaries.tracked_on', '=', 'rep_day_revisions.tracked_on');
            })
            ->where(function ($query) use ($today): void {
                $query->where(function ($neverBuilt) use ($today): void {
                    $neverBuilt->whereNull('rep_day_summaries.id')
                        ->where('rep_day_revisions.tracked_on', '<', $today);
                })->orWhereColumn('rep_day_summaries.source_revision', '<>', 'rep_day_revisions.revision');
            })
            ->orderBy('rep_day_revisions.tracked_on')
            ->orderBy('rep_day_revisions.sales_rep_id')
            ->toBase()
            ->get(['rep_day_revisions.sales_rep_id', 'rep_day_revisions.tracked_on'])
            ->map(fn (object $row): array => [
                'sales_rep_id' => (int) $row->sales_rep_id,
                'tracked_on' => substr((string) $row->tracked_on, 0, 10),
            ])
            ->all();
    }
}
