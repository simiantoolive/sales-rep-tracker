<?php

namespace Database\Seeders;

use App\Models\LocationPing;
use App\Models\SalesRep;
use App\Services\Tracking\RepDayProcessor;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Generates realistic 09:00-17:00 shifts (pings stop at the shift end, as the
 * phone app must): walking legs along drifting headings, real
 * stops (15-45 min) and short pauses (< 15 min) that must not count as stops,
 * all with GPS jitter. Yesterday is processed into summaries; today stays raw.
 */
class DemoLocationSeeder extends Seeder
{
    private const PING_INTERVAL_SECONDS = 30;

    private const METERS_PER_DEGREE = 111320.0;

    private const BASE_LATITUDE = 6.9271;

    private const BASE_LONGITUDE = 79.8612;

    public function run(RepDayProcessor $processor): void
    {
        $today = TrackingDay::today();
        $yesterday = $today->subDay();
        $now = CarbonImmutable::now(TrackingDay::timezone());

        foreach (SalesRep::query()->orderBy('id')->get() as $salesRep) {
            mt_srand($salesRep->id * 7919);

            $this->generateShift($salesRep, $yesterday->setTime(9, 0), $yesterday->setTime(17, 0));
            $this->generateShift($salesRep, $today->setTime(9, 0), min($now, $today->setTime(17, 0)));

            $processor->process($salesRep->id, $yesterday);
        }
    }

    private function generateShift(SalesRep $salesRep, CarbonImmutable $shiftStart, CarbonImmutable $shiftEnd): void
    {
        if ($shiftEnd <= $shiftStart) {
            return;
        }

        $latitude = self::BASE_LATITUDE + $this->randomBetween(-0.03, 0.03);
        $longitude = self::BASE_LONGITUDE + $this->randomBetween(-0.01, 0.02);
        $heading = $this->randomBetween(0, 360);
        $moment = $shiftStart;
        $isWalking = true;
        $rows = [];

        while ($moment < $shiftEnd) {
            $phaseEnd = $moment->addMinutes($isWalking ? mt_rand(8, 25) : $this->stopMinutes());
            $speed = $this->randomBetween(1.1, 1.6);

            while ($moment < $phaseEnd && $moment < $shiftEnd) {
                if ($isWalking) {
                    $heading += $this->randomBetween(-20, 20);
                    $distance = $speed * self::PING_INTERVAL_SECONDS;
                    $latitude += cos(deg2rad($heading)) * $distance / self::METERS_PER_DEGREE;
                    $longitude += sin(deg2rad($heading)) * $distance / ($this->metersPerDegreeLongitude($latitude));
                }

                $jitterMeters = $isWalking ? 4 : 10;

                $rows[] = [
                    'sales_rep_id' => $salesRep->id,
                    'recorded_at' => $moment->utc()->format(TrackingDay::STORAGE_FORMAT),
                    'latitude' => round($latitude + $this->randomBetween(-$jitterMeters, $jitterMeters) / self::METERS_PER_DEGREE, 6),
                    'longitude' => round($longitude + $this->randomBetween(-$jitterMeters, $jitterMeters) / $this->metersPerDegreeLongitude($latitude), 6),
                    'accuracy_meters' => round($this->randomBetween(4, 18), 1),
                    'speed_mps' => $isWalking ? round($speed, 2) : 0.0,
                ];

                $moment = $moment->addSeconds(self::PING_INTERVAL_SECONDS);
            }

            $isWalking = ! $isWalking;
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            LocationPing::query()->insertOrIgnore($chunk);
        }
    }

    /**
     * Mostly real stops, with roughly one in three being a short pause.
     */
    private function stopMinutes(): int
    {
        return mt_rand(1, 3) === 1 ? mt_rand(3, 12) : mt_rand(16, 45);
    }

    private function metersPerDegreeLongitude(float $latitude): float
    {
        return self::METERS_PER_DEGREE * cos(deg2rad($latitude));
    }

    private function randomBetween(float $min, float $max): float
    {
        return $min + (mt_rand() / mt_getrandmax()) * ($max - $min);
    }
}
