<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Attendance\Actions\BulkReleaseQuarantinedPunches;
use Modules\Attendance\Actions\ListQuarantinedPunches;
use Modules\Attendance\Actions\ReviewQuarantinedPunch;
use Modules\Attendance\Http\Requests\QuarantineBatchRequest;
use Modules\Attendance\Http\Requests\QuarantineRequest;
use Modules\Attendance\Http\Requests\ReleaseQuarantinedPunchRequest;
use Modules\Attendance\Http\Requests\VoidQuarantinedPunchRequest;
use Modules\Attendance\Http\Resources\AttendancePunchResource;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;

/**
 * @tags Attendance
 */
final class QuarantinedPunchController
{
    /**
     * List quarantined device punches.
     *
     * `attendance.manage` (HR). Device punches dated before the correction window or in the future (security audit
     * G-04) are stored but NOT applied until HR releases them. Oldest first; your own punches are not listed.
     */
    public function index(QuarantineRequest $request, ListQuarantinedPunches $action): AnonymousResourceCollection
    {
        $deviceId = $request->deviceId();
        $collection = AttendancePunchResource::collection($action->handle($request->viewer(), $deviceId, $request->perPage()));

        // H-16: with a device filter, the device's offline period behind the waiting batch (null when nothing waits, and
        // always null without a device filter: one response shape).
        return $collection->additional(['meta' => ['offline_period' => $deviceId === null ? null : $action->offlinePeriod($deviceId)]]);
    }

    /**
     * Release a device's quarantined batch.
     *
     * `attendance.manage` (HR). After an outage the device pushes its buffer late: release it in one action (optionally
     * narrowed by `from` / `to` punch days or `punch_ids`). Your own punches stay quarantined and are returned in
     * `skipped`. One audit row lists every released id; the days are recalculated.
     *
     * @response array{data: array{released: list<string>, skipped: list<string>}}
     */
    public function releaseBatch(QuarantineBatchRequest $request, BulkReleaseQuarantinedPunches $action): JsonResponse
    {
        $device = AttendanceDevice::query()->findOrFail($request->string('device_id')->toString());
        $from = $request->filled('from') ? CarbonImmutable::parse($request->string('from')->toString()) : null;
        $to = $request->filled('to') ? CarbonImmutable::parse($request->string('to')->toString()) : null;

        $result = $action->handle($device, $request->viewer(), $request->string('reason')->toString(), $from, $to, $request->punchIds());

        return response()->json(['data' => ['released' => $result['released'], 'skipped' => $result['skipped_own']]]);
    }

    /**
     * Release a quarantined punch.
     *
     * `attendance.manage`, never for your own punch. The punch counts from now on and its day is recalculated.
     */
    public function release(ReleaseQuarantinedPunchRequest $request, AttendancePunch $punch, ReviewQuarantinedPunch $action): AttendancePunchResource
    {
        return new AttendancePunchResource($action->handle($punch, $request->viewer(), true, $request->reason()));
    }

    /**
     * Void a quarantined punch.
     *
     * `attendance.manage`, never for your own punch. Kept for the record, never applied.
     */
    public function void(VoidQuarantinedPunchRequest $request, AttendancePunch $punch, ReviewQuarantinedPunch $action): AttendancePunchResource
    {
        return new AttendancePunchResource($action->handle($punch, $request->viewer(), false, $request->reason()));
    }
}
