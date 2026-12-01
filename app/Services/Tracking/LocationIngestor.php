<?php

namespace App\Services\Tracking;

use App\Models\LocationPing;
use App\Models\SalesRep;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent, atomic batch ingestion of device pings.
 *
 * The whole batch and the revision bump of every affected day are written in
 * ONE transaction: either all new pings are stored and every affected summary
 * is invalidated, or nothing is. Rebuilds are queued only after commit.
 */
final class LocationIngestor
{
    private const INSERT_CHUNK_SIZE = 500;

    public function __construct(
        private RepDayRevisions $revisions,
        private RepDayRebuildDispatcher $rebuildDispatcher,
    ) {}

    /**
     * Pings must already be validated (coordinates, timestamps, shift window,
     * no conflicting timestamps inside the batch).
     *
     * @param  list<array{latitude: float|string, longitude: float|string, recorded_at: string, accuracy_meters?: float|string|null, speed_mps?: float|string|null}>  $pings
     * @return array{received: int, stored: int, duplicates: int, conflicts: int, conflicting_indexes: list<int>}
     */
    public function ingest(SalesRep $salesRep, array $pings): array
    {
        $rowsByTimestamp = [];
        $indexByTimestamp = [];

        foreach ($pings as $index => $ping) {
            $recordedAt = CarbonImmutable::parse($ping['recorded_at'])->utc()->startOfSecond();
            $timestamp = $recordedAt->format(TrackingDay::STORAGE_FORMAT);

            if (isset($rowsByTimestamp[$timestamp])) {
                continue;
            }

            $indexByTimestamp[$timestamp] = $index;
            $rowsByTimestamp[$timestamp] = [
                'sales_rep_id' => $salesRep->id,
                'recorded_at' => $timestamp,
                'latitude' => round((float) $ping['latitude'], 6),
                'longitude' => round((float) $ping['longitude'], 6),
                'accuracy_meters' => isset($ping['accuracy_meters']) ? (float) $ping['accuracy_meters'] : null,
                'speed_mps' => isset($ping['speed_mps']) ? (float) $ping['speed_mps'] : null,
                'local_date' => TrackingDay::localDateOf($recordedAt),
            ];
        }

        $outcome = DB::transaction(function () use ($salesRep, $rowsByTimestamp, $indexByTimestamp): array {
            $existing = $this->existingPings($salesRep->id, array_keys($rowsByTimestamp));
            $newRows = [];
            $conflictingIndexes = [];

            foreach ($rowsByTimestamp as $timestamp => $row) {
                if (! isset($existing[$timestamp])) {
                    $newRows[] = $row;
                } elseif (! $this->sameCoordinates($existing[$timestamp], $row)) {
                    $conflictingIndexes[] = $indexByTimestamp[$timestamp];
                }
            }

            $stored = 0;

            foreach (array_chunk($newRows, self::INSERT_CHUNK_SIZE) as $chunk) {
                $stored += LocationPing::query()->insertOrIgnore(array_map(
                    fn (array $row): array => array_diff_key($row, ['local_date' => true]),
                    $chunk,
                ));
            }

            $affectedDates = array_values(array_unique(array_column($newRows, 'local_date')));
            $this->revisions->bump($salesRep->id, $affectedDates);

            return ['stored' => $stored, 'conflicting_indexes' => $conflictingIndexes];
        });

        $this->queueRebuilds($salesRep, array_values(array_unique(array_column($rowsByTimestamp, 'local_date'))));

        $received = count($pings);
        $conflicts = count($outcome['conflicting_indexes']);

        return [
            'received' => $received,
            'stored' => $outcome['stored'],
            'duplicates' => $received - $outcome['stored'] - $conflicts,
            'conflicts' => $conflicts,
            'conflicting_indexes' => $outcome['conflicting_indexes'],
        ];
    }

    /**
     * Runs after commit for every date in the batch, including duplicate-only
     * retries, so a rebuild whose earlier dispatch failed is requested again.
     *
     * @param  list<string>  $dates
     */
    private function queueRebuilds(SalesRep $salesRep, array $dates): void
    {
        foreach ($dates as $date) {
            if ($this->revisions->needsRebuild($salesRep->id, $date)) {
                $this->rebuildDispatcher->dispatch($salesRep->id, $date);
            }
        }
    }

    /**
     * @param  list<string>  $timestamps
     * @return array<string, object{latitude: mixed, longitude: mixed}>
     */
    private function existingPings(int $salesRepId, array $timestamps): array
    {
        $existing = [];

        foreach (array_chunk($timestamps, self::INSERT_CHUNK_SIZE) as $chunk) {
            LocationPing::query()
                ->toBase()
                ->where('sales_rep_id', $salesRepId)
                ->whereIn('recorded_at', $chunk)
                ->get(['recorded_at', 'latitude', 'longitude'])
                ->each(function (object $row) use (&$existing): void {
                    $existing[substr((string) $row->recorded_at, 0, 19)] = $row;
                });
        }

        return $existing;
    }

    /**
     * @param  object{latitude: mixed, longitude: mixed}  $stored
     * @param  array{latitude: float, longitude: float}  $incoming
     */
    private function sameCoordinates(object $stored, array $incoming): bool
    {
        return round((float) $stored->latitude, 6) === $incoming['latitude']
            && round((float) $stored->longitude, 6) === $incoming['longitude'];
    }
}
