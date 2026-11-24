<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Employees\Models\Employee;
use Modules\Leave\Actions\ListAvailableLeaveTypes;
use Modules\Leave\Actions\ListLeaveTypes;
use Modules\Leave\Actions\SaveLeaveType;
use Modules\Leave\Http\Requests\BalancesRequest;
use Modules\Leave\Http\Requests\ListLeaveTypesRequest;
use Modules\Leave\Http\Requests\SaveLeaveTypeRequest;
use Modules\Leave\Http\Resources\LeaveTypeResource;
use Modules\Leave\Models\LeaveType;

/**
 * @tags Leave: types
 */
final class LeaveTypeController
{
    /**
     * List leave types.
     *
     * Any logged-in user (for dropdowns). System types first, then by Arabic name. Paginated.
     */
    public function index(ListLeaveTypesRequest $request, ListLeaveTypes $action): AnonymousResourceCollection
    {
        return LeaveTypeResource::collection($action->handle($request->activeFilter(), $request->perPage()));
    }

    /**
     * Create a leave type.
     *
     * Requires `leave_types.manage` (hr). The rule fields must form a consistent combination (422 otherwise):
     * minutes types need a monthly_quota or none balance plus step/min/max minutes; day rules and minute rules
     * cannot be mixed; carry-over only for accrual_monthly.
     */
    public function store(SaveLeaveTypeRequest $request, SaveLeaveType $action): LeaveTypeResource
    {
        /** @status 201 */
        return new LeaveTypeResource($action->handle(null, $request->typeAttributes()));
    }

    /**
     * Update a leave type.
     *
     * Requires `leave_types.manage`. On system types the unit and balance mode cannot change. Types are never
     * deleted: set `is_active` to false.
     */
    public function update(SaveLeaveTypeRequest $request, LeaveType $leaveType, SaveLeaveType $action): LeaveTypeResource
    {
        return new LeaveTypeResource($action->handle($leaveType, $request->typeAttributes()));
    }

    /**
     * Leave types an employee can request.
     *
     * The employee, their department manager (subtree) or `leave.view_all`. Active types the employee may
     * use on `date` (default today): eligibility per employment type of that date (I2) and the gender rule.
     */
    public function available(BalancesRequest $request, Employee $employee, ListAvailableLeaveTypes $action): AnonymousResourceCollection
    {
        return LeaveTypeResource::collection($action->handle($employee, $request->atDate()));
    }
}
