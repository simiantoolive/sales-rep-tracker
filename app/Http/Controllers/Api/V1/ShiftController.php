<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ShiftResource;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ShiftController extends Controller
{
    /**
     * Start a shift for the authenticated rep at the current server time.
     *
     * The partial unique index `shifts_one_active_per_user` guarantees at most
     * one active shift per user, so concurrent requests cannot both succeed.
     */
    public function start(Request $request): JsonResponse
    {
        Gate::authorize('start', Shift::class);

        /** @var User $user */
        $user = $request->user();

        try {
            // The transaction gives the insert its own savepoint, so a constraint
            // violation does not abort an enclosing transaction.
            $shift = DB::transaction(fn (): Shift => $user->shifts()->create([
                'started_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'You already have an active shift.'], 409);
        }

        return (new ShiftResource($shift))->response()->setStatusCode(201);
    }

    /**
     * End the authenticated rep's active shift at the current server time.
     *
     * The row lock serialises concurrent "end" requests for the same shift.
     */
    public function end(Request $request): ShiftResource|JsonResponse
    {
        Gate::authorize('end', Shift::class);

        /** @var User $user */
        $user = $request->user();

        $shift = DB::transaction(function () use ($user): ?Shift {
            $shift = $user->shifts()->active()->lockForUpdate()->first();

            $shift?->update(['ended_at' => now()]);

            return $shift;
        });

        if ($shift === null) {
            return response()->json(['message' => 'You do not have an active shift.'], 409);
        }

        return new ShiftResource($shift);
    }
}
