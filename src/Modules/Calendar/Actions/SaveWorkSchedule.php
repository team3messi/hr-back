<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Services\ScheduleDayData;
use Modules\Calendar\Services\WorkCalendar;

/**
 * Creates or updates a schedule. `$days` (when not null) replaces all days. Rules:
 * hours may not be placed on a weekend day from settings (P1); a normal shift ends after it
 * starts, a night shift (crosses_midnight) ends before its start time, on the next day.
 */
final readonly class SaveWorkSchedule
{
    public function __construct(private WorkCalendar $calendar) {}

    /**
     * @param  array<string, mixed>  $attributes  name_ar, name_en, is_active
     * @param  list<ScheduleDayData>|null  $days
     */
    public function handle(?WorkSchedule $schedule, array $attributes, ?array $days): WorkSchedule
    {
        if ($days !== null) {
            $this->validateDays($days);
        }

        return DB::transaction(function () use ($schedule, $attributes, $days): WorkSchedule {
            $schedule ??= new WorkSchedule(['is_active' => true]);
            $schedule->fill($attributes)->save();

            if ($days !== null) {
                $schedule->days()->delete();

                foreach ($days as $day) {
                    $schedule->days()->create([
                        'weekday' => $day->weekday,
                        'starts_at' => $day->startsAt,
                        'ends_at' => $day->endsAt,
                        'crosses_midnight' => $day->crossesMidnight,
                    ]);
                }
            }

            return $schedule->load('days');
        });
    }

    /** @param  list<ScheduleDayData>  $days */
    private function validateDays(array $days): void
    {
        $errors = [];
        $weekend = $this->calendar->weekendDays();

        foreach ($days as $i => $day) {
            if (in_array($day->weekday, $weekend, true)) {
                $errors["days.{$i}.weekday"] = __('calendar.weekend_hours');
            }

            $valid = $day->crossesMidnight ? $day->endsAt < $day->startsAt : $day->endsAt > $day->startsAt;

            if (! $valid) {
                $errors["days.{$i}.ends_at"] = __($day->crossesMidnight ? 'calendar.night_shift_times' : 'calendar.shift_times');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
