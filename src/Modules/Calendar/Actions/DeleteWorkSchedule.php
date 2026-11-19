<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;

/** Deletes a schedule; blocked while any assignment or override uses it. */
final class DeleteWorkSchedule
{
    public function handle(WorkSchedule $schedule): void
    {
        $inUse = $schedule->assignments()->exists()
            || ScheduleOverride::query()->where('work_schedule_id', $schedule->id)->exists();

        if ($inUse) {
            throw ValidationException::withMessages(['schedule' => __('calendar.schedule_in_use')]);
        }

        $schedule->delete();
    }
}
