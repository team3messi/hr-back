<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\Holiday;

/**
 * Creates or updates a holiday. Rules:
 *  - A new holiday without ends_on is a single day. Moving a single-day holiday (only starts_on sent)
 *    moves its ends_on too, so it stays a single day.
 *  - ends_on is on or after starts_on.
 *  - A yearly-repeating holiday is at most MAX_YEARLY_DAYS days long, both ends included (owner decision).
 */
final class SaveHoliday
{
    public const int MAX_YEARLY_DAYS = 31;

    /** @param  array<string, mixed>  $attributes */
    public function handle(?Holiday $holiday, array $attributes): Holiday
    {
        $holiday ??= new Holiday(['repeats_yearly' => false]);
        $wasSingleDay = $holiday->exists && $holiday->starts_on->isSameDay($holiday->ends_on);
        $holiday->fill($attributes);

        $keepsSingleDay = ! $holiday->exists || ($wasSingleDay && array_key_exists('starts_on', $attributes));

        if (! array_key_exists('ends_on', $attributes) && $keepsSingleDay) {
            $holiday->ends_on = $holiday->starts_on;
        }

        if ($holiday->ends_on->lessThan($holiday->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => __('calendar.ends_before_starts')]);
        }

        if ($holiday->repeats_yearly && $holiday->starts_on->diffInDays($holiday->ends_on) + 1 > self::MAX_YEARLY_DAYS) {
            throw ValidationException::withMessages(['ends_on' => __('calendar.yearly_holiday_too_long', ['days' => self::MAX_YEARLY_DAYS])]);
        }

        $holiday->save();

        return $holiday;
    }
}
