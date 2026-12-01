<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Business Timezone
    |--------------------------------------------------------------------------
    |
    | Pings are always stored in UTC. A "day" in every report (stop report,
    | zone report, day view, nightly processing) is the calendar day in this
    | timezone, so a shift is never split at UTC midnight.
    |
    */

    'timezone' => env('TRACKING_TIMEZONE', 'UTC'),

    /*
    |--------------------------------------------------------------------------
    | Working Shift
    |--------------------------------------------------------------------------
    |
    | Reps are tracked only during the shift, in the business timezone above:
    | start is inclusive, end is exclusive (09:00:00 <= t < 17:00:00). The
    | recorded (device) timestamp decides eligibility, never the upload time.
    | Uploads containing out-of-shift pings are rejected, and every report,
    | summary and map only reads pings inside the shift. Overnight shifts
    | (end before start) are not supported.
    |
    */

    'shift' => [
        'start' => env('TRACKING_SHIFT_START', '09:00'),
        'end' => env('TRACKING_SHIFT_END', '17:00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Stop Detection
    |--------------------------------------------------------------------------
    |
    | A stop is a run of consecutive pings that all stay within the radius of
    | the run's centroid for at least the minimum duration.
    |
    */

    'stop_radius_meters' => (float) env('TRACKING_STOP_RADIUS_METERS', 50),

    'stop_min_duration_minutes' => (int) env('TRACKING_STOP_MIN_DURATION_MINUTES', 15),

    /*
    |--------------------------------------------------------------------------
    | Analysis Filters
    |--------------------------------------------------------------------------
    |
    | Pings with a reported accuracy worse than this are still stored (zero
    | data loss) but are ignored by the analysis, so a single bad GPS fix
    | cannot break a stop or teleport a rep into a zone.
    |
    */

    'max_accuracy_meters' => (float) env('TRACKING_MAX_ACCURACY_METERS', 100),

    /*
    |--------------------------------------------------------------------------
    | Zone Time Accounting
    |--------------------------------------------------------------------------
    |
    | Time between two consecutive pings is attributed to a zone. Gaps longer
    | than this cap (device off, no signal) only contribute the cap, so a
    | device that went silent does not inflate the time spent in a zone.
    |
    */

    'zone_max_gap_minutes' => (int) env('TRACKING_ZONE_MAX_GAP_MINUTES', 10),

    /*
    |--------------------------------------------------------------------------
    | Track Compression
    |--------------------------------------------------------------------------
    |
    | Tolerance used by Douglas-Peucker when simplifying processed tracks
    | before they are stored as encoded polylines.
    |
    */

    'simplify_tolerance_meters' => (float) env('TRACKING_SIMPLIFY_TOLERANCE_METERS', 5),

    /*
    |--------------------------------------------------------------------------
    | Ingestion
    |--------------------------------------------------------------------------
    */

    'ingest_max_batch' => (int) env('TRACKING_INGEST_MAX_BATCH', 1000),

    /*
    |--------------------------------------------------------------------------
    | Demo Seeder
    |--------------------------------------------------------------------------
    |
    | Password for the seeded manager@example.com account. Set it in your local
    | .env only; when empty the seeder generates one and prints it once.
    |
    */

    'demo_manager_password' => env('DEMO_MANAGER_PASSWORD'),

];
