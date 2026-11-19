<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Attendance\Actions\LinkUnmatchedPunches;
use Modules\Attendance\Actions\ListUnmatchedPunches;
use Modules\Attendance\Http\Requests\LinkUnmatchedPunchesRequest;
use Modules\Attendance\Http\Requests\ListUnmatchedPunchesRequest;
use Modules\Attendance\Http\Resources\LinkedPunchesResource;
use Modules\Attendance\Http\Resources\UnmatchedFingerprintResource;

/**
 * @tags Attendance unmatched punches
 */
final class UnmatchedPunchController
{
    /**
     * List unmatched fingerprint IDs.
     *
     * Requires `attendance.manage` (hr). Punches whose fingerprint ID belongs to no employee (voided ones excluded),
     * grouped by fingerprint ID with their count and first / last time. Paginated, most recently seen first.
     */
    public function index(ListUnmatchedPunchesRequest $request, ListUnmatchedPunches $action): AnonymousResourceCollection
    {
        return UnmatchedFingerprintResource::collection($action->handle($request->perPage()));
    }

    /**
     * Link a fingerprint ID to an employee.
     *
     * Requires `attendance.manage` (hr). Sets the employee's fingerprint ID if empty and assigns every unmatched,
     * non-voided punch with that ID to the employee, then recalculates the affected days. 422 when the employee
     * already has a different fingerprint ID, another employee has this one, or there are no unmatched punches for it.
     */
    public function link(LinkUnmatchedPunchesRequest $request, LinkUnmatchedPunches $action): LinkedPunchesResource
    {
        return new LinkedPunchesResource($action->handle(
            $request->string('fingerprint_id')->trim()->toString(),
            $request->string('employee_id')->toString(),
        ));
    }
}
