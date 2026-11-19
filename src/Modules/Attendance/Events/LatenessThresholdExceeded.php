<?php

declare(strict_types=1);

namespace Modules\Attendance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** T3: monthly late + early-leave minutes first exceeded the threshold. Notify the manager + HR (once per month). */
final readonly class LatenessThresholdExceeded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $employeeId, public int $year, public int $month, public int $minutes) {}
}
