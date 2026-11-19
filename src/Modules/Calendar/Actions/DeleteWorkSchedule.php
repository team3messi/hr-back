<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\WorkSchedule;

/** Deletes a schedule; blocked while any assignment or override uses it. */
final class DeleteWorkSchedule
{
    public function handle(WorkSchedule $schedule): void
    {
        if ($schedule->isInUse()) {
            throw ValidationException::withMessages(['schedule' => __('calendar.schedule_in_use')]);
        }

        $schedule->delete();
    }
}
