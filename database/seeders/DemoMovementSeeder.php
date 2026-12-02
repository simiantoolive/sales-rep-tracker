<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Shift;
use App\Models\User;
use App\Services\Tracking\LocationIngestor;
use App\Services\Tracking\ShiftDayProcessor;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * DEVELOPMENT-ONLY dummy movement history for the two existing rep users.
 *
 * Run via `php artisan migrate --seed` (in local/testing) or directly with
 * `php artisan db:seed --class=DemoMovementSeeder`.
 *
 * Creates or reuses one completed shift per rep for each of the previous three
 * business days, ingests 30-second GPS readings through `LocationIngestor`,
 * and calculates `rep_day_summaries` and `rep_day_segments` through
 * `ShiftDayProcessor` (never manually fabricating summaries or revisions).
 */
class DemoMovementSeeder extends Seeder
{
    /**
     * Environments in which the demo movement seeder may run.
     *
     * @var list<string>
     */
    private const ALLOWED_ENVIRONMENTS = ['local', 'testing'];

    /**
     * Sampling interval between GPS readings in seconds.
     */
    public const PING_INTERVAL_SECONDS = 30;

    /**
     * Number of previous business days to seed per rep.
     */
    public const DAYS_TO_SEED = 3;

    /**
     * Shared geographic polygon ("Central Market Zone") visited by both reps
     * at different times and for different durations on each seeded day.
     *
     * @var list<array{lat: float, lng: float}>
     */
    public const SHARED_ZONE_POLYGON = [
        ['lat' => 12.973000, 'lng' => 77.593000],
        ['lat' => 12.973000, 'lng' => 77.598000],
        ['lat' => 12.978000, 'lng' => 77.598000],
        ['lat' => 12.978000, 'lng' => 77.593000],
        ['lat' => 12.973000, 'lng' => 77.593000],
    ];

    /**
     * Seed completed sample shifts, ingest raw GPS readings, and process
     * each shift-day through the real tracking services.
     */
    public function run(LocationIngestor $ingestor, ShiftDayProcessor $processor): void
    {
        $environment = app()->environment();

        if (! in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new RuntimeException(
                "DemoMovementSeeder is development-only and refuses to run in the [{$environment}] environment."
            );
        }

        $reps = User::query()
            ->where('role', UserRole::Rep)
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($reps->count() < 2) {
            throw new RuntimeException(
                'DemoMovementSeeder requires at least two existing rep users. Run DemoUserSeeder first.'
            );
        }

        $businessTimezone = TrackingDay::businessTimezone();
        $today = CarbonImmutable::now($businessTimezone)->startOfDay();

        $days = [];
        for ($daysAgo = self::DAYS_TO_SEED; $daysAgo >= 1; $daysAgo--) {
            $days[] = $today->subDays($daysAgo);
        }

        $totalInsertedPings = 0;
        $totalDuplicates = 0;

        foreach ($reps->values() as $repIndex => $rep) {
            $schedule = $repIndex === 0 ? $this->firstRepSchedule() : $this->secondRepSchedule();

            foreach ($days as $dayIndex => $businessDay) {
                $dateString = $businessDay->toDateString();
                $shiftStartLocal = $businessDay->setTime($schedule['start_hour'], $schedule['start_minute'], 0);
                $shiftEndLocal = $shiftStartLocal->addMinutes($this->totalMinutes($schedule['legs']));

                $shiftStartUtc = $shiftStartLocal->utc();
                $shiftEndUtc = $shiftEndLocal->utc();

                $shift = Shift::query()
                    ->where('user_id', $rep->id)
                    ->where('started_at', $shiftStartUtc)
                    ->where('ended_at', $shiftEndUtc)
                    ->first();

                $shiftState = 'existing';

                if ($shift === null) {
                    $shift = $rep->shifts()->create([
                        'started_at' => $shiftStartUtc,
                        'ended_at' => $shiftEndUtc,
                    ]);
                    $shiftState = 'created';
                }

                $readings = $this->buildReadings($rep, $shiftStartLocal, $schedule['legs'], $dayIndex);
                $result = $ingestor->ingest($rep, $shift, $readings);

                $totalInsertedPings += $result->inserted;
                $totalDuplicates += $result->duplicates;

                $datesToProcess = $result->affectedDates !== [] ? $result->affectedDates : [$dateString];
                foreach ($datesToProcess as $trackedOn) {
                    $processor->process($shift, $trackedOn);
                }

                $this->command?->line(sprintf(
                    'Rep #%d (%s) %s: shift #%d (%s, %s–%s %s) -> inserted %d, duplicates %d',
                    $rep->id,
                    $rep->email,
                    $dateString,
                    $shift->id,
                    $shiftState,
                    $shiftStartLocal->format('H:i'),
                    $shiftEndLocal->format('H:i'),
                    $businessTimezone,
                    $result->inserted,
                    $result->duplicates,
                ));
            }
        }

        $this->command?->line("Totals: inserted {$totalInsertedPings} readings, skipped {$totalDuplicates} duplicates.");
    }

    /**
     * Morning route for the first rep (09:00–12:00 business time).
     *
     * Planned stops (>= 15 min): 25 min, 30 min (inside shared zone), 20 min.
     * Short pause (< 15 min): 10 min.
     * Shared zone visit: ~09:52–10:36 (~44 min).
     *
     * @return array{start_hour: int, start_minute: int, legs: list<array{kind: string, minutes: int, from: array{float, float}, to: array{float, float}}>}
     */
    private function firstRepSchedule(): array
    {
        return [
            'start_hour' => 9,
            'start_minute' => 0,
            'legs' => [
                ['kind' => 'walk', 'minutes' => 20, 'from' => [12.968000, 77.590000], 'to' => [12.971000, 77.592000]],
                ['kind' => 'stop', 'minutes' => 25, 'from' => [12.971000, 77.592000], 'to' => [12.971000, 77.592000]],
                ['kind' => 'walk', 'minutes' => 15, 'from' => [12.971000, 77.592000], 'to' => [12.975500, 77.595500]],
                ['kind' => 'stop', 'minutes' => 30, 'from' => [12.975500, 77.595500], 'to' => [12.975500, 77.595500]],
                ['kind' => 'walk', 'minutes' => 10, 'from' => [12.975500, 77.595500], 'to' => [12.979500, 77.599000]],
                ['kind' => 'pause', 'minutes' => 10, 'from' => [12.979500, 77.599000], 'to' => [12.979500, 77.599000]],
                ['kind' => 'walk', 'minutes' => 20, 'from' => [12.979500, 77.599000], 'to' => [12.982000, 77.602000]],
                ['kind' => 'stop', 'minutes' => 20, 'from' => [12.982000, 77.602000], 'to' => [12.982000, 77.602000]],
                ['kind' => 'walk', 'minutes' => 15, 'from' => [12.982000, 77.602000], 'to' => [12.975000, 77.601000]],
                ['kind' => 'walk', 'minutes' => 15, 'from' => [12.975000, 77.601000], 'to' => [12.969000, 77.599000]],
            ],
        ];
    }

    /**
     * Afternoon route for the second rep (13:00–16:00 business time).
     *
     * Planned stops (>= 15 min): 22 min, 20 min (inside shared zone), 28 min.
     * Short pause (< 15 min): 8 min.
     * Shared zone visit: ~14:03:30–14:36:30 (~33 min).
     *
     * @return array{start_hour: int, start_minute: int, legs: list<array{kind: string, minutes: int, from: array{float, float}, to: array{float, float}}>}
     */
    private function secondRepSchedule(): array
    {
        return [
            'start_hour' => 13,
            'start_minute' => 0,
            'legs' => [
                ['kind' => 'walk', 'minutes' => 20, 'from' => [12.966000, 77.596000], 'to' => [12.970500, 77.596500]],
                ['kind' => 'stop', 'minutes' => 22, 'from' => [12.970500, 77.596500], 'to' => [12.970500, 77.596500]],
                ['kind' => 'walk', 'minutes' => 10, 'from' => [12.970500, 77.596500], 'to' => [12.972000, 77.596000]],
                ['kind' => 'pause', 'minutes' => 8, 'from' => [12.972000, 77.596000], 'to' => [12.972000, 77.596000]],
                ['kind' => 'walk', 'minutes' => 10, 'from' => [12.972000, 77.596000], 'to' => [12.975000, 77.595000]],
                ['kind' => 'stop', 'minutes' => 20, 'from' => [12.975000, 77.595000], 'to' => [12.975000, 77.595000]],
                ['kind' => 'walk', 'minutes' => 10, 'from' => [12.975000, 77.595000], 'to' => [12.979500, 77.594500]],
                ['kind' => 'walk', 'minutes' => 15, 'from' => [12.979500, 77.594500], 'to' => [12.982500, 77.592000]],
                ['kind' => 'stop', 'minutes' => 28, 'from' => [12.982500, 77.592000], 'to' => [12.982500, 77.592000]],
                ['kind' => 'walk', 'minutes' => 18, 'from' => [12.982500, 77.592000], 'to' => [12.975000, 77.591000]],
                ['kind' => 'walk', 'minutes' => 19, 'from' => [12.975000, 77.591000], 'to' => [12.968500, 77.591500]],
            ],
        ];
    }

    /**
     * Sum the duration of all legs in minutes.
     *
     * @param  list<array{kind: string, minutes: int, from: array{float, float}, to: array{float, float}}>  $legs
     */
    private function totalMinutes(array $legs): int
    {
        $minutes = 0;

        foreach ($legs as $leg) {
            $minutes += $leg['minutes'];
        }

        return $minutes;
    }

    /**
     * Build 30-second GPS reading payloads for `LocationIngestor`.
     *
     * @param  list<array{kind: string, minutes: int, from: array{float, float}, to: array{float, float}}>  $legs
     * @return list<array{
     *     reading_id: string,
     *     latitude: float,
     *     longitude: float,
     *     recorded_at: CarbonImmutable,
     *     received_at: CarbonImmutable,
     *     accuracy_meters: float,
     *     speed_mps: float
     * }>
     */
    private function buildReadings(
        User $rep,
        CarbonImmutable $shiftStartLocal,
        array $legs,
        int $dayIndex,
    ): array {
        $readings = [];
        $dateString = $shiftStartLocal->toDateString();
        $offsetSeconds = 0;
        $stepIndex = 0;

        foreach ($legs as $legIndex => $leg) {
            $legDurationSeconds = $leg['minutes'] * 60;
            $legSteps = intdiv($legDurationSeconds, self::PING_INTERVAL_SECONDS);
            $isLastLeg = $legIndex === count($legs) - 1;
            $endStep = $isLastLeg ? $legSteps : $legSteps - 1;

            for ($i = 0; $i <= $endStep; $i++) {
                $fraction = $legSteps > 0 ? $i / $legSteps : 0.0;
                [$lat, $lng] = $this->coordinateForStep($leg, $fraction, $dayIndex, $stepIndex);

                $recordedAtUtc = $shiftStartLocal->addSeconds($offsetSeconds)->utc();
                $receiptDelay = 2 + (($stepIndex + $dayIndex * 3) % 14);

                $readings[] = [
                    'reading_id' => $this->deterministicUuid($rep->id, $dateString, $offsetSeconds),
                    'latitude' => round($lat, 6),
                    'longitude' => round($lng, 6),
                    'recorded_at' => $recordedAtUtc,
                    'received_at' => $recordedAtUtc->addSeconds($receiptDelay),
                    'accuracy_meters' => round(4.5 + (($stepIndex * 7 + $dayIndex * 5) % 130) / 10, 1),
                    'speed_mps' => $this->speedForLeg($leg, $stepIndex),
                ];

                $offsetSeconds += self::PING_INTERVAL_SECONDS;
                $stepIndex++;
            }
        }

        return $readings;
    }

    /**
     * Interpolate a coordinate for a walk leg or apply small (< 10 m) GPS jitter for a stop/pause.
     *
     * @param  array{kind: string, minutes: int, from: array{float, float}, to: array{float, float}}  $leg
     * @return array{float, float}
     */
    private function coordinateForStep(array $leg, float $fraction, int $dayIndex, int $stepIndex): array
    {
        $baseLat = $leg['from'][0] + ($leg['to'][0] - $leg['from'][0]) * $fraction;
        $baseLng = $leg['from'][1] + ($leg['to'][1] - $leg['from'][1]) * $fraction;

        // Keep jitter within ~7 m (~0.00006 deg), well inside a 50 m stop radius.
        $angle = ($stepIndex * 0.7) + ($dayIndex * 1.1);
        $radius = $leg['kind'] === 'walk' ? 0.000025 : 0.00006;

        return [
            $baseLat + sin($angle) * $radius,
            $baseLng + cos($angle) * $radius,
        ];
    }

    /**
     * Calculate a realistic non-negative speed in m/s for the leg.
     *
     * @param  array{kind: string, minutes: int, from: array{float, float}, to: array{float, float}}  $leg
     */
    private function speedForLeg(array $leg, int $stepIndex): float
    {
        if ($leg['kind'] !== 'walk') {
            return round(($stepIndex % 3) * 0.05, 2);
        }

        $dLatMeters = ($leg['to'][0] - $leg['from'][0]) * 111_111.0;
        $dLngMeters = ($leg['to'][1] - $leg['from'][1]) * 108_275.0;
        $distanceMeters = hypot($dLatMeters, $dLngMeters);
        $baseSpeed = $distanceMeters / ($leg['minutes'] * 60);

        return round(max(0.5, $baseSpeed + (($stepIndex % 5) - 2) * 0.05), 2);
    }

    /**
     * Build a deterministic RFC 4122 UUID so repeated runs reuse the exact same reading_id.
     */
    private function deterministicUuid(int $userId, string $dateString, int $offsetSeconds): string
    {
        $hash = md5("demo-movement|{$userId}|{$dateString}|{$offsetSeconds}");
        $version = '5'.substr($hash, 13, 3);
        $variant = dechex((hexdec($hash[16]) & 0x3) | 0x8).substr($hash, 17, 3);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            $version,
            $variant,
            substr($hash, 20, 12),
        );
    }
}
