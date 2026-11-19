<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Controllers;

use Modules\Calendar\Actions\GetEmployeeSchedule;
use Modules\Calendar\Http\Requests\EmployeeScheduleRequest;
use Modules\Calendar\Http\Resources\EmployeeScheduleResource;
use Modules\Employees\Models\Employee;

/**
 * @tags Calendar: working days
 */
final class EmployeeScheduleController
{
    /**
     * An employee's schedule and hours on a date.
     *
     * The employee themselves, their department manager (whole subtree) or `schedules.view_all`.
     * Resolution: override > employee assignment > department assignment (nearest ancestor) >
     * company assignment. `hours` is null on weekends/holidays or weekdays without hours.
     */
    public function __invoke(EmployeeScheduleRequest $request, Employee $employee, GetEmployeeSchedule $action): EmployeeScheduleResource
    {
        return new EmployeeScheduleResource($action->handle($employee, $request->scheduleDate()));
    }
}
