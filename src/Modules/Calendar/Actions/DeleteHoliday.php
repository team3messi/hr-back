<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Modules\Calendar\Models\Holiday;

final class DeleteHoliday
{
    public function handle(Holiday $holiday): void
    {
        $holiday->delete();
    }
}
