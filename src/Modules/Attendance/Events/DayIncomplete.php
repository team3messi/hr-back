<?php

declare(strict_types=1);

namespace Modules\Attendance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** T4: a past working day has only one punch. Notify the employee to submit a correction (within the window). */
final readonly class DayIncomplete implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $employeeId, public string $date) {}
}
