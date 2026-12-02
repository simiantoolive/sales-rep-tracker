<?php

namespace App\Services\Tracking;

use RuntimeException;

/**
 * Thrown when an uploaded reading_id already exists (in the database or earlier
 * in the same batch) with different shift, coordinates, timestamp, or metrics.
 */
class ConflictingReadingException extends RuntimeException
{
    /**
     * @param  list<string>  $readingIds
     */
    public function __construct(
        public readonly array $readingIds,
        string $message = 'One or more reading_id values conflict with previously recorded data.',
    ) {
        parent::__construct($message);
    }
}
