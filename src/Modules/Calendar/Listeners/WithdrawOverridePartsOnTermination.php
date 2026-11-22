<?php

declare(strict_types=1);

namespace Modules\Calendar\Listeners;

use Modules\Calendar\Actions\DiscardPendingScheduleOverride;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Identity\Models\User;

/** Q-CL2 (owner): the schedule-override requests a terminated employee made and that still wait are withdrawn. */
final readonly class WithdrawOverridePartsOnTermination
{
    public function __construct(private DiscardPendingScheduleOverride $discard) {}

    public function handle(EmployeeTerminated $event): void
    {
        foreach (User::query()->where('employee_id', $event->employeeId)->get() as $user) {
            $this->discard->forTermination($user, $event->employeeId);
        }
    }
}
