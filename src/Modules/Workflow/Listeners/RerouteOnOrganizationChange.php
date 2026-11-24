<?php

declare(strict_types=1);

namespace Modules\Workflow\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Workflow\Actions\RerouteIneligibleApprovers;

/**
 * Pending manager steps must not wait for someone who can no longer decide them: when a department gets a new
 * manager (or none), or an employee is terminated, their pending steps are re-resolved right away (after the
 * change commits) instead of at the next daily run. Also when someone is given the CEO / Deputy seat (V29).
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

    /** L-V29d: someone given the CEO / Deputy seat no longer holds manager steps: they move to HR right away. */
    public function protectedRolesChanged(ProtectedRolesChanged $event): void
    {
        if (array_intersect($event->added, [Role::Ceo->value, Role::DeputyCeo->value]) === []) {
            return;
        }

        $employeeId = User::query()->whereKey($event->userId)->value('employee_id');

        if (is_string($employeeId)) {
            $this->reroute->handle([$employeeId]);
        }
    }

    public function employeeTerminated(EmployeeTerminated $event): void
    {
        $this->reroute->handle([$event->employeeId]);
    }
}
