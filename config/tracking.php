<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Business Timezone
    |--------------------------------------------------------------------------
    |
    | Calendar date (`tracked_on`) for summaries and revisions is computed in
    | this timezone. All stored timestamps remain UTC.
    |
    */
    'business_timezone' => env('TRACKING_BUSINESS_TIMEZONE', env('APP_TIMEZONE', 'UTC')),

    /*
    |--------------------------------------------------------------------------
    | Location Ingestion
    |--------------------------------------------------------------------------
    */
    'ingest' => [
        'max_batch_size' => (int) env('TRACKING_MAX_BATCH_SIZE', 500),
        'max_future_skew_seconds' => (int) env('TRACKING_MAX_FUTURE_SKEW_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Stop Detection
    |--------------------------------------------------------------------------
    |
    | A qualifying stop requires every reading in the window to remain within
    | `radius_meters` of the window's centroid for at least
    | `min_duration_seconds`, with no gap larger than `max_gap_seconds`.
    |
    */
    'stops' => [
        'radius_meters' => (float) env('TRACKING_STOP_RADIUS_METERS', 50.0),
        'min_duration_seconds' => (int) env('TRACKING_STOP_MIN_DURATION_SECONDS', 900),
        'max_gap_seconds' => (int) env('TRACKING_STOP_MAX_GAP_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Track Simplification
    |--------------------------------------------------------------------------
    */
    'track' => [
        'simplify_tolerance_meters' => (float) env('TRACKING_SIMPLIFY_TOLERANCE_METERS', 10.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Zone Visits
    |--------------------------------------------------------------------------
    */
    'zones' => [
        'max_vertices' => (int) env('TRACKING_ZONE_MAX_VERTICES', 50),
        'max_gap_seconds' => (int) env('TRACKING_ZONE_MAX_GAP_SECONDS', 300),
    ],
];
