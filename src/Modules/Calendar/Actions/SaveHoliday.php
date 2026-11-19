<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\Holiday;

/**
 * Creates or updates a holiday. A new holiday without ends_on is a single day. Rules: ends_on on
 * or after starts_on; a yearly-repeating holiday must be shorter than one year.
 */
final class SaveHoliday
{
    /** @param  array<string, mixed>  $attributes */
    public function handle(?Holiday $holiday, array $attributes): Holiday
    {
        $holiday ??= new Holiday(['repeats_yearly' => false]);
        $holiday->fill($attributes);

        if (! array_key_exists('ends_on', $attributes) && ! $holiday->exists) {
            $holiday->ends_on = $holiday->starts_on;
        }

        if ($holiday->ends_on->lessThan($holiday->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => __('calendar.ends_before_starts')]);
        }

        if ($holiday->repeats_yearly && $holiday->ends_on->greaterThanOrEqualTo($holiday->starts_on->copy()->addYear())) {
            throw ValidationException::withMessages(['ends_on' => __('calendar.yearly_holiday_too_long')]);
        }

        $holiday->save();

        return $holiday;
    }
}
