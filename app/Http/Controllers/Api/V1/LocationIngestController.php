<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreLocationPingsRequest;
use App\Models\Shift;
use App\Models\User;
use App\Services\Tracking\ConflictingReadingException;
use App\Services\Tracking\LocationIngestor;
use Illuminate\Http\JsonResponse;

class LocationIngestController extends Controller
{
    /**
     * Ingest a batch of GPS readings for the authenticated rep's shift.
     */
    public function __invoke(
        StoreLocationPingsRequest $request,
        Shift $shift,
        LocationIngestor $ingestor,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        /** @var list<array{
         *     reading_id: string,
         *     latitude: float|int|string,
         *     longitude: float|int|string,
         *     recorded_at: string,
         *     accuracy_meters?: float|int|string|null,
         *     speed_mps?: float|int|string|null
         * }> $readings
         */
        $readings = $request->validated('readings');

        try {
            $result = $ingestor->ingest($user, $shift, $readings);
        } catch (ConflictingReadingException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'conflicting_reading_ids' => $exception->readingIds,
            ], 409);
        }

        return response()->json([
            'data' => [
                'shift_id' => $shift->id,
                'received' => $result->received,
                'inserted' => $result->inserted,
                'duplicates' => $result->duplicates,
            ],
        ], $result->inserted > 0 ? 201 : 200);
    }
}
