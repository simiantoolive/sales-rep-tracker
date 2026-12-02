<?php

namespace App\Services\Tracking;

/**
 * Summary of a single location-ping batch ingestion.
 */
final readonly class IngestResult
{
    /**
     * @param  list<string>  $affectedDates
     */
    public function __construct(
        public int $received,
        public int $inserted,
        public int $duplicates,
        public array $affectedDates,
    ) {}
}
