<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Attendance\Actions\ListAttendanceLogs;
use Modules\Attendance\Actions\ListFingerprints;
use Modules\Attendance\Actions\RelinkFingerprint;
use Modules\Attendance\Http\Requests\ListAttendanceLogsRequest;
use Modules\Attendance\Http\Requests\ListFingerprintsRequest;
use Modules\Attendance\Http\Requests\RelinkFingerprintRequest;
use Modules\Attendance\Http\Resources\AttendanceLogResource;
use Modules\Attendance\Http\Resources\FingerprintResource;
use Modules\Attendance\Http\Resources\LinkedPunchesResource;
use Modules\Identity\Models\User;

/**
 * @tags Attendance fingerprints
 */
final class FingerprintController
{
    /**
     * List fingerprint IDs.
     *
     * Requires `attendance.manage`. Every fingerprint ID found on stored device / import punches (voided and quarantined
     * ones not counted), with the employee holding it, most recently seen first. `unmapped=1` only IDs nobody holds,
     * `unmapped=0` only linked ones. NOT paginated: one row per ID on the device.
     */
    public function index(ListFingerprintsRequest $request, ListFingerprints $action): AnonymousResourceCollection
    {
        return FingerprintResource::collection($action->handle($request->unmapped()));
    }

    /**
     * Link, re-link or unlink a fingerprint ID.
     *
     * Requires `attendance.manage`; never your own record. `employee_id` = the employee (UUID) or null to unlink.
     * Clears the ID from whoever held it, replaces the employee's other ID, and moves ALL stored device / import
     * punches of this ID to the employee (voided ones too; null when unlinking), then recalculates the affected days
     * of every employee involved. 422 when a deleted employee holds the ID. `linked_punches` = punches whose owner changed.
     */
    public function update(RelinkFingerprintRequest $request, string $fingerprintId, RelinkFingerprint $action): LinkedPunchesResource
    {
        $user = $request->user();
        assert($user instanceof User);

        return new LinkedPunchesResource($action->handle($fingerprintId, $request->employeeId(), $user));
    }

    /**
     * List raw punches.
     *
     * Requires `attendance.manage`. Paginated, newest first, read-only: filter by `employee_id` and the days `from` /
     * `to` (Y-m-d, Asia/Baghdad). All sources; voided punches are flagged.
     */
    public function logs(ListAttendanceLogsRequest $request, ListAttendanceLogs $action): AnonymousResourceCollection
    {
        return AttendanceLogResource::collection($action->handle(
            $request->filled('employee_id') ? $request->string('employee_id')->toString() : null,
            $request->filled('from') ? $request->string('from')->toString() : null,
            $request->filled('to') ? $request->string('to')->toString() : null,
            $request->perPage(),
        ));
    }
}
