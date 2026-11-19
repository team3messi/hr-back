<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Modules\Calendar\Models\ScheduleOverride;

/** Deletes an override; its targets are removed by the database (cascade). */
final class DeleteScheduleOverride
{
    public function handle(ScheduleOverride $override): void
    {
        $override->delete();
    }
}
