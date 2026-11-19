<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\Leave\Actions\SaveEntitlementDefaults;
use Modules\Leave\Http\Requests\SaveEntitlementDefaultsRequest;
use Modules\Leave\Models\LeaveType;

/**
 * @tags Leave: types
 */
final class EntitlementDefaultController
{
    /**
     * Eligibility and default entitlements of a leave type.
     *
     * Any logged-in user. One row per employment type: `is_eligible` (may employees of this type use it, I2)
     * and `amount` (days per year, or minutes per month for hourly leave; null = no balance / not set = 0).
     * Amounts are pro-rated per employee by their schedule at runtime (I3).
     *
     * @response array{data: list<array{employment_type: string, is_eligible: bool, amount: float|null}>}
     */
    public function show(LeaveType $leaveType, SaveEntitlementDefaults $action): JsonResponse
    {
        Gate::authorize('viewAny', LeaveType::class);

        return response()->json(['data' => $action->list($leaveType)]);
    }

    /**
     * Set eligibility and default entitlements of a leave type.
     *
     * Requires `leave_types.manage` (hr). Body `{"entitlements": {"trainee": {"is_eligible": false}, "permanent":
     * {"amount": 21}}}`: only the employment types and fields sent change. Types without a balance (unpaid,
     * maternity) take eligibility only. Hourly amounts are minutes and must be multiples of the step.
     *
     * @response array{data: list<array{employment_type: string, is_eligible: bool, amount: float|null}>}
     */
    public function update(SaveEntitlementDefaultsRequest $request, LeaveType $leaveType, SaveEntitlementDefaults $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($leaveType, $request->changes())]);
    }
}
