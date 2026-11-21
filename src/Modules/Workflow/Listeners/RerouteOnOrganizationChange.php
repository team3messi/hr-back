<?php

declare(strict_types=1);

namespace Modules\Workflow\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Organization\Models\Department;
use Modules\Workflow\Actions\RerouteIneligibleApprovers;

/**
 * Pending manager steps must not wait for someone who can no longer decide them: when a department gets a new
 * manager (or none), or an employee is terminated, their pending steps are re-resolved right away (after the
 * change commits) instead of at the next daily run.
 */
final readonly class RerouteOnOrganizationChange
{
    public function __construct(private RerouteIneligibleApprovers $reroute) {}

    public function departmentUpdated(Department $department): void
    {
        if (! $department->wasChanged('manager_employee_id')) {
            return;
        }

        $previousManagerId = $department->getOriginal('manager_employee_id');

        if (! is_string($previousManagerId)) {
            return;
        }

        DB::afterCommit(fn () => $this->reroute->handle([$previousManagerId]));
    }

    public function employeeTerminated(EmployeeTerminated $event): void
    {
        $this->reroute->handle([$event->employeeId]);
    }
}
