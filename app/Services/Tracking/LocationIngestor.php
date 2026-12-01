<?php

namespace App\Services\Tracking;

use App\Jobs\ProcessRepDay;
use App\Models\LocationPing;
use App\Models\RepDaySummary;
use App\Models\SalesRep;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;

/**
 * Idempotent batch ingestion of device pings.
 */
final class LocationIngestor
{
    private const INSERT_CHUNK_SIZE = 500;

    /**
     * @param  list<array{latitude: float|string, longitude: float|string, recorded_at: string, accuracy_meters?: float|string|null, speed_mps?: float|string|null}>  $pings
     * @return array{received: int, stored: int, duplicates: int}
     */
    public function ingest(SalesRep $salesRep, array $pings): array
    {
        $rows = [];
        $touchedDates = [];

        foreach ($pings as $ping) {
            $recordedAt = CarbonImmutable::parse($ping['recorded_at'])->utc()->startOfSecond();
            $touchedDates[TrackingDay::localDateOf($recordedAt)] = true;

            $rows[] = [
                'sales_rep_id' => $salesRep->id,
                'recorded_at' => $recordedAt->format(TrackingDay::STORAGE_FORMAT),
                'latitude' => round((float) $ping['latitude'], 6),
                'longitude' => round((float) $ping['longitude'], 6),
                'accuracy_meters' => isset($ping['accuracy_meters']) ? (float) $ping['accuracy_meters'] : null,
                'speed_mps' => isset($ping['speed_mps']) ? (float) $ping['speed_mps'] : null,
            ];
        }

        $stored = 0;

        foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
            $stored += LocationPing::query()->insertOrIgnore($chunk);
        }

        if ($stored > 0) {
            $this->reprocessPastDays($salesRep, array_keys($touchedDates));
        }

        return [
            'received' => count($rows),
            'stored' => $stored,
            'duplicates' => count($rows) - $stored,
        ];
    }

    /**
     * Late uploads (e.g. a device that was offline) invalidate already processed
     * days, which are then rebuilt in the background so no data is lost.
     *
     * @param  list<string>  $dates
     */
    private function reprocessPastDays(SalesRep $salesRep, array $dates): void
    {
        $today = TrackingDay::today()->toDateString();
        $pastDates = array_values(array_filter($dates, fn (string $date): bool => $date < $today));

        if ($pastDates === []) {
            return;
        }

        RepDaySummary::query()
            ->where('sales_rep_id', $salesRep->id)
            ->whereIn('tracked_on', $pastDates)
            ->update(['is_stale' => true]);

        foreach ($pastDates as $date) {
            ProcessRepDay::dispatch($salesRep->id, $date);
        }
    }
}
