<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Modules\Calendar\Models\ScheduleAssignment;

final class DeleteScheduleAssignment
{
    public function handle(ScheduleAssignment $assignment): void
    {
        $assignment->delete();
    }
}
