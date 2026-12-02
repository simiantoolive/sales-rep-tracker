<?php

namespace App\Services\Tracking;

use App\Models\Shift;
use App\Models\User;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Atomically ingests batches of raw GPS readings for a shift, detects
 * duplicate retries vs. conflicting reading_id reuse, increments affected
 * `rep_day_revisions`, and marks matching `rep_day_summaries` stale.
 */
class LocationIngestor
{
    private const INSERT_CHUNK_SIZE = 500;

    /**
     * Ingest a validated batch of GPS readings for the given user and shift.
     *
     * @param  list<array{
     *     reading_id: string,
     *     latitude: float|int|string,
     *     longitude: float|int|string,
     *     recorded_at: string|CarbonImmutable,
     *     accuracy_meters?: float|int|string|null,
     *     speed_mps?: float|int|string|null,
     *     received_at?: string|CarbonImmutable|null
     * }>  $readings
     *
     * @throws ConflictingReadingException
     */
    public function ingest(
        User $user,
        Shift $shift,
        array $readings,
        ?CarbonImmutable $receivedAt = null,
    ): IngestResult {
        $receivedCount = count($readings);

        if ($receivedCount === 0) {
            return new IngestResult(0, 0, 0, []);
        }

        $serverReceivedAt = ($receivedAt ?? CarbonImmutable::now('UTC'))->utc();

        // 1. Canonicalise and deduplicate within the incoming payload.
        $uniqueByReadingId = [];
        $inBatchDuplicates = 0;
        $conflictingIds = [];

        foreach ($readings as $raw) {
            $item = $this->normalizeReading($raw, $user->id, $shift->id, $serverReceivedAt);
            $id = $item['reading_id'];

            if (isset($uniqueByReadingId[$id])) {
                if (! $this->readingsMatch($uniqueByReadingId[$id], $item)) {
                    $conflictingIds[$id] = true;
                } else {
                    $inBatchDuplicates++;
                }

                continue;
            }

            $uniqueByReadingId[$id] = $item;
        }

        if ($conflictingIds !== []) {
            throw new ConflictingReadingException(array_keys($conflictingIds));
        }

        return DB::transaction(function () use (
            $user,
            $shift,
            $receivedCount,
            $inBatchDuplicates,
            $uniqueByReadingId,
            $serverReceivedAt,
        ): IngestResult {
            $readingIds = array_keys($uniqueByReadingId);

            // 2. Check existing rows for this user to distinguish safe retries from conflicts.
            $existingRows = $this->fetchExistingReadings($user->id, $readingIds);
            $dbDuplicates = 0;
            $toInsert = [];
            $conflicts = [];

            foreach ($uniqueByReadingId as $id => $incoming) {
                if (isset($existingRows[$id])) {
                    if (! $this->readingsMatch($existingRows[$id], $incoming)) {
                        $conflicts[] = $id;
                    } else {
                        $dbDuplicates++;
                    }

                    continue;
                }

                $toInsert[$id] = $incoming;
            }

            if ($conflicts !== []) {
                throw new ConflictingReadingException($conflicts);
            }

            // 3. Batch-insert new readings; if a concurrent request raced on the same
            //    reading_id, re-check the persisted rows to reject any conflicting race.
            $insertedCount = 0;
            $insertedDates = [];

            if ($toInsert !== []) {
                $dbRows = [];
                foreach ($toInsert as $item) {
                    $dbRows[] = [
                        'user_id' => $item['user_id'],
                        'shift_id' => $item['shift_id'],
                        'reading_id' => $item['reading_id'],
                        'latitude' => $item['latitude'],
                        'longitude' => $item['longitude'],
                        'recorded_at' => $item['recorded_at']->format('Y-m-d H:i:sP'),
                        'received_at' => $item['received_at']->format('Y-m-d H:i:sP'),
                        'accuracy_meters' => $item['accuracy_meters'],
                        'speed_mps' => $item['speed_mps'],
                    ];
                }

                foreach (array_chunk($dbRows, self::INSERT_CHUNK_SIZE) as $chunk) {
                    $insertedCount += DB::table('location_pings')->insertOrIgnore($chunk);
                }

                $racedDuplicates = count($toInsert) - $insertedCount;

                if ($racedDuplicates > 0) {
                    $persisted = $this->fetchExistingReadings($user->id, array_keys($toInsert));
                    $racedConflicts = [];

                    foreach ($toInsert as $id => $incoming) {
                        if (isset($persisted[$id]) && ! $this->readingsMatch($persisted[$id], $incoming)) {
                            $racedConflicts[] = $id;
                        }
                    }

                    if ($racedConflicts !== []) {
                        throw new ConflictingReadingException($racedConflicts);
                    }

                    $dbDuplicates += $racedDuplicates;
                }

                // 4. Only bump revisions and mark summaries stale when at least one new row was stored.
                if ($insertedCount > 0) {
                    foreach ($toInsert as $item) {
                        $date = TrackingDay::dateFor($item['recorded_at']);
                        $insertedDates[$date] = true;
                    }

                    $affectedDates = array_keys($insertedDates);
                    sort($affectedDates);

                    $nowTimestamp = $serverReceivedAt->format('Y-m-d H:i:sP');

                    foreach ($affectedDates as $trackedOn) {
                        DB::statement(
                            'INSERT INTO rep_day_revisions (user_id, shift_id, tracked_on, revision, created_at, updated_at)
                             VALUES (?, ?, ?, 1, ?, ?)
                             ON CONFLICT (shift_id, tracked_on)
                             DO UPDATE SET revision = rep_day_revisions.revision + 1, updated_at = EXCLUDED.updated_at',
                            [$user->id, $shift->id, $trackedOn, $nowTimestamp, $nowTimestamp],
                        );

                        DB::table('rep_day_summaries')
                            ->where('shift_id', $shift->id)
                            ->where('tracked_on', $trackedOn)
                            ->update([
                                'is_stale' => true,
                                'updated_at' => $nowTimestamp,
                            ]);
                    }
                }
            }

            $affectedDatesList = array_keys($insertedDates);
            sort($affectedDatesList);

            return new IngestResult(
                received: $receivedCount,
                inserted: $insertedCount,
                duplicates: $inBatchDuplicates + $dbDuplicates,
                affectedDates: $affectedDatesList,
            );
        });
    }

    /**
     * Normalise an incoming reading into canonical comparison & insert form.
     *
     * @param  array<string, mixed>  $raw
     * @return array{
     *     user_id: int,
     *     shift_id: int,
     *     reading_id: string,
     *     latitude: string,
     *     longitude: string,
     *     recorded_at: CarbonImmutable,
     *     received_at: CarbonImmutable,
     *     accuracy_meters: float|null,
     *     speed_mps: float|null
     * }
     */
    private function normalizeReading(
        array $raw,
        int $userId,
        int $shiftId,
        CarbonImmutable $serverReceivedAt,
    ): array {
        $recordedAt = $raw['recorded_at'] instanceof CarbonImmutable
            ? $raw['recorded_at']->utc()
            : CarbonImmutable::parse((string) $raw['recorded_at'])->utc();

        $receivedAt = isset($raw['received_at'])
            ? ($raw['received_at'] instanceof CarbonImmutable
                ? $raw['received_at']->utc()
                : CarbonImmutable::parse((string) $raw['received_at'])->utc())
            : $serverReceivedAt;

        return [
            'user_id' => $userId,
            'shift_id' => $shiftId,
            'reading_id' => strtolower((string) $raw['reading_id']),
            'latitude' => number_format((float) $raw['latitude'], 6, '.', ''),
            'longitude' => number_format((float) $raw['longitude'], 6, '.', ''),
            'recorded_at' => $recordedAt,
            'received_at' => $receivedAt,
            'accuracy_meters' => array_key_exists('accuracy_meters', $raw) && $raw['accuracy_meters'] !== null
                ? (float) $raw['accuracy_meters']
                : null,
            'speed_mps' => array_key_exists('speed_mps', $raw) && $raw['speed_mps'] !== null
                ? (float) $raw['speed_mps']
                : null,
        ];
    }

    /**
     * Fetch existing rows for the given user and reading IDs, keyed by lowercase UUID.
     *
     * @param  list<string>  $readingIds
     * @return array<string, array{
     *     shift_id: int,
     *     latitude: string,
     *     longitude: string,
     *     recorded_at: CarbonImmutable,
     *     accuracy_meters: float|null,
     *     speed_mps: float|null
     * }>
     */
    private function fetchExistingReadings(int $userId, array $readingIds): array
    {
        $existing = [];

        foreach (array_chunk($readingIds, self::INSERT_CHUNK_SIZE) as $chunk) {
            $rows = DB::table('location_pings')
                ->where('user_id', $userId)
                ->whereIn('reading_id', $chunk)
                ->get(['shift_id', 'reading_id', 'latitude', 'longitude', 'recorded_at', 'accuracy_meters', 'speed_mps']);

            foreach ($rows as $row) {
                $existing[strtolower((string) $row->reading_id)] = [
                    'shift_id' => (int) $row->shift_id,
                    'latitude' => number_format((float) $row->latitude, 6, '.', ''),
                    'longitude' => number_format((float) $row->longitude, 6, '.', ''),
                    'recorded_at' => CarbonImmutable::parse((string) $row->recorded_at)->utc(),
                    'accuracy_meters' => $row->accuracy_meters !== null ? (float) $row->accuracy_meters : null,
                    'speed_mps' => $row->speed_mps !== null ? (float) $row->speed_mps : null,
                ];
            }
        }

        return $existing;
    }

    /**
     * Determine whether two canonical readings carry identical payload data
     * (excluding server-assigned `received_at`).
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function readingsMatch(array $a, array $b): bool
    {
        return $a['shift_id'] === $b['shift_id']
            && $a['latitude'] === $b['latitude']
            && $a['longitude'] === $b['longitude']
            && $a['recorded_at']->format('Y-m-d H:i:s') === $b['recorded_at']->format('Y-m-d H:i:s')
            && $this->nullableFloatsEqual($a['accuracy_meters'], $b['accuracy_meters'])
            && $this->nullableFloatsEqual($a['speed_mps'], $b['speed_mps']);
    }

    /**
     * Compare two nullable floats within floating-point tolerance.
     */
    private function nullableFloatsEqual(?float $a, ?float $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        return abs($a - $b) < 1e-6;
    }
}
