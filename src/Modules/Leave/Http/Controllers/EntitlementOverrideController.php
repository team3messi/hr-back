<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Leave\Actions\CreateEntitlementOverride;
use Modules\Leave\Http\Requests\PaginationRequest;
use Modules\Leave\Http\Requests\StoreEntitlementOverrideRequest;
use Modules\Leave\Http\Resources\EntitlementOverrideResource;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Policies\LeaveBalancePolicy;

/**
 * @tags Leave: balances
 */
final class EntitlementOverrideController
{
    /**
     * List an employee's entitlement overrides.
     *
     * The employee, their department manager (subtree) or `leave.view_all`. Newest effective date first.
     */
    public function index(PaginationRequest $request, Employee $employee): AnonymousResourceCollection
    {
        Gate::authorize(LeaveBalancePolicy::VIEW, [$employee]);

        return EntitlementOverrideResource::collection(
            EmployeeLeaveEntitlement::query()
                ->with('leaveType')
                ->where('employee_id', $employee->id)
                ->orderByDesc('effective_from')
                ->paginate($request->perPage()),
        );
    }

    /**
     * Add an entitlement override.
     *
     * Requires `leave_balances.manage` (hr). The amount is final (never pro-rated) and applies from
     * `effective_from` until the next override of the same type. Not for types without a balance.
     */
    public function store(StoreEntitlementOverrideRequest $request, Employee $employee, CreateEntitlementOverride $action): EntitlementOverrideResource
    {
        /** @status 201 */
        return new EntitlementOverrideResource($action->handle(
            $employee,
            LeaveType::query()->findOrFail($request->string('leave_type_id')->toString()),
            $request->float('amount'),
            $request->string('effective_from')->toString(),
            $request->optionalReason(),
            $this->actorId($request),
        ));
    }

    /**
     * Delete an entitlement override.
     *
     * Requires `leave_balances.manage`. Accruals already posted are kept; projections change.
     */
    public function destroy(EmployeeLeaveEntitlement $entitlement): Response
    {
        Gate::authorize(LeaveBalancePolicy::MANAGE, [Employee::withTrashed()->findOrFail($entitlement->employee_id)]);

        $entitlement->delete();

        return response()->noContent();
    }

    private function actorId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
