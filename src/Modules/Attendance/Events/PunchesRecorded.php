<?php

declare(strict_types=1);

namespace Modules\Attendance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * New or changed punches for one employee: the calculator recalculates these dates (T9).
 * Dispatched by PunchRecorder (device, import, manual, correction) and when unmatched punches get linked.
 */
final readonly class PunchesRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $dates  Y-m-d attendance dates (the day a punch belongs to, before night-shift attribution) */
    public function __construct(public string $employeeId, public array $dates) {}
}
