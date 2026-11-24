<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Attendance\Actions\RecordManualPunch;
use Modules\Attendance\Actions\ReplaceWithManualPunch;
use Modules\Attendance\Actions\VoidPunch;
use Modules\Attendance\Http\Requests\StoreManualPunchRequest;
use Modules\Attendance\Http\Requests\UpdatePunchRequest;
use Modules\Attendance\Http\Requests\VoidPunchRequest;
use Modules\Attendance\Http\Resources\AttendancePunchResource;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Models\User;

/**
 * HR direct punches (T5, `attendance.manage`): add, change the time of, or void a punch, always with a reason.
 * Punches are never deleted; every change is audited and the day is recalculated.
 *
 * @tags Attendance: punches
 */
final class AttendancePunchController
{
    /**
     * Add a manual punch.
     *
     * For any employee (terminated included). Local time, not in the future.
     */
    public function store(StoreManualPunchRequest $request, RecordManualPunch $action): AttendancePunchResource
    {
        /** @status 201 */
        return new AttendancePunchResource($action->handle($this->user($request), $request->employee(), $request->punchedAt(), $request->reason()));
    }

    /**
     * Change a punch's time.
     *
     * Voids the punch and adds a new manual punch with the new time (history kept). Returns the new punch (201).
     * 422 for a voided or unmatched punch.
     */
    public function update(UpdatePunchRequest $request, AttendancePunch $punch, ReplaceWithManualPunch $action): JsonResponse
    {
        $replacement = $action->handle($punch, $this->user($request), $request->punchedAt(), $request->reason());

        return (new AttendancePunchResource($replacement))->response()->setStatusCode(201);
    }

    /**
     * Void a punch.
     *
     * It stays visible, flagged as voided with the reason. 422 when already voided or unmatched.
     */
    public function void(VoidPunchRequest $request, AttendancePunch $punch, VoidPunch $action): AttendancePunchResource
    {
        return new AttendancePunchResource($action->handle($punch, $this->user($request), $request->reason()));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
