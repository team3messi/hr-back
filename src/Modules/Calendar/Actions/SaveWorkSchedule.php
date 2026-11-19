<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Models\WorkScheduleDay;
use Modules\Calendar\Models\WorkScheduleVersion;
use Modules\Calendar\Services\ScheduleDayData;
use Modules\Calendar\Services\WorkCalendar;

/**
 * Creates or updates a schedule. Hours are versioned by date (owner decision 2026-11-19):
 *  - Creating a schedule creates its first version, effective from $effectiveFrom (default today).
 *  - Sending `$days` on update creates a NEW version effective from $effectiveFrom (required), or replaces
 *    the version that already starts on that date. Once any assignment or override uses the schedule,
 *    $effectiveFrom must be today or later, so past dates keep the hours that applied then.
 *
 * Rules for a version's days: no hours on a weekend day from settings (P1); a normal shift ends after it
 * starts, a night shift (crosses_midnight) ends before its start time, on the next day, and not after the
 * start of the next weekday's hours in the same version.
 */
final readonly class SaveWorkSchedule
{
    public function __construct(private WorkCalendar $calendar) {}

    /**
     * @param  array<string, mixed>  $attributes  name_ar, name_en, is_active
     * @param  list<ScheduleDayData>|null  $days  null = hours unchanged (update) / no hours yet (create)
     */
    public function handle(?WorkSchedule $schedule, array $attributes, ?array $days, ?CarbonImmutable $effectiveFrom): WorkSchedule
    {
        if ($days !== null) {
            $this->validateDays($days);
        }

        return DB::transaction(function () use ($schedule, $attributes, $days, $effectiveFrom): WorkSchedule {
            if ($schedule === null) {
                $schedule = new WorkSchedule(['is_active' => true]);
                $schedule->fill($attributes)->save();
                $this->saveVersion($schedule, $effectiveFrom ?? CarbonImmutable::today(), $days ?? []);
            } else {
                // Serializes concurrent version edits of the same schedule.
                WorkSchedule::query()->whereKey($schedule->id)->lockForUpdate()->first();
                $schedule->fill($attributes)->save();

                if ($days !== null) {
                    $this->saveVersion($schedule, $this->checkedEffectiveFrom($schedule, $effectiveFrom), $days);
                }
            }

            return $schedule->load(['versions.days', 'currentVersion.days']);
        });
    }

    private function checkedEffectiveFrom(WorkSchedule $schedule, ?CarbonImmutable $effectiveFrom): CarbonImmutable
    {
        if ($effectiveFrom === null) {
            throw ValidationException::withMessages(['effective_from' => __('calendar.effective_from_required')]);
        }

        if ($effectiveFrom->lessThan(CarbonImmutable::today()) && $schedule->isInUse()) {
            throw ValidationException::withMessages(['effective_from' => __('calendar.version_in_past')]);
        }

        return $effectiveFrom;
    }

    /** @param  list<ScheduleDayData>  $days */
    private function saveVersion(WorkSchedule $schedule, CarbonImmutable $effectiveFrom, array $days): void
    {
        $version = $schedule->versions()->firstOrCreate(['effective_from' => $effectiveFrom->toDateString()]);

        if (! $version->wasRecentlyCreated) {
            // One by one (not a mass delete) so each removed day is audit-logged.
            $version->days->each(fn (WorkScheduleDay $day) => $day->delete());
        }

        $this->createDays($version, $days);
    }

    /** @param  list<ScheduleDayData>  $days */
    private function createDays(WorkScheduleVersion $version, array $days): void
    {
        foreach ($days as $day) {
            $version->days()->create([
                'weekday' => $day->weekday,
                'starts_at' => $day->startsAt,
                'ends_at' => $day->endsAt,
                'crosses_midnight' => $day->crossesMidnight,
            ]);
        }
    }

    /** @param  list<ScheduleDayData>  $days */
    private function validateDays(array $days): void
    {
        $errors = [];
        $weekend = $this->calendar->weekendDays();
        $byWeekday = [];

        foreach ($days as $day) {
            $byWeekday[$day->weekday] = $day;
        }

        foreach ($days as $i => $day) {
            if (in_array($day->weekday, $weekend, true)) {
                $errors["days.{$i}.weekday"] = __('calendar.weekend_hours');
            }

            $valid = $day->crossesMidnight ? $day->endsAt < $day->startsAt : $day->endsAt > $day->startsAt;

            if (! $valid) {
                $errors["days.{$i}.ends_at"] = __($day->crossesMidnight ? 'calendar.night_shift_times' : 'calendar.shift_times');

                continue;
            }

            // A night shift must end before the next weekday's hours start (no overlapping shifts).
            $next = $byWeekday[($day->weekday + 1) % 7] ?? null;

            if ($day->crossesMidnight && $next !== null && $day->endsAt > $next->startsAt) {
                $errors["days.{$i}.ends_at"] = __('calendar.night_shift_overlap');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
