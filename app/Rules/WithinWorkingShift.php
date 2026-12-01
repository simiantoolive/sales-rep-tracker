<?php

namespace App\Rules;

use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Throwable;

/**
 * The ping's RECORDED time (not its upload time) must fall inside the working
 * shift of its business day: start inclusive, end exclusive.
 */
class WithinWorkingShift implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        try {
            $recordedAt = CarbonImmutable::parse($value);
        } catch (Throwable) {
            return;
        }

        if (TrackingDay::isWithinShift($recordedAt)) {
            return;
        }

        $local = $recordedAt->setTimezone(TrackingDay::timezone())->format('Y-m-d H:i:s');

        $fail("The :attribute ({$local}) is outside the working shift (".TrackingDay::shiftLabel().'). Out-of-shift locations are not accepted.');
    }
}
