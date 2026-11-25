<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Actions\ListFingerprintCorrections;
use Modules\Attendance\Actions\ShowFingerprintCorrection;
use Modules\Attendance\Actions\SubmitFingerprintCorrection;
use Modules\Attendance\Actions\WithdrawFingerprintCorrection;
use Modules\Attendance\Http\Requests\ListCorrectionsRequest;
use Modules\Attendance\Http\Requests\SubmitCorrectionRequest;
use Modules\Attendance\Http\Requests\WithdrawCorrectionRequest;
use Modules\Attendance\Http\Resources\FingerprintCorrectionResource;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * Fingerprint corrections (T7): employee → department manager → HR on the approval engine; decisions through
 * `approval-steps/{id}/approve|reject`. On final approval the corrected punches are added and the day recalculated.
 *
 * @tags Attendance: corrections
 */
final class FingerprintCorrectionController
{
    /**
     * List fingerprint corrections.
     *
     * Own, submitted by me, those of employees in departments I manage (subtree); `attendance.view_all` sees all.
     */
    public function index(ListCorrectionsRequest $request, ListFingerprintCorrections $action): AnonymousResourceCollection
    {
        return FingerprintCorrectionResource::collection($action->handle(
            $this->user($request),
            $request->status(),
            $request->employeeId(),
            $request->mineOnly(),
            $request->perPage(),
        ));
    }

    /**
     * Submit a fingerprint correction.
     *
     * For myself, or on behalf of an employee I manage (`employee_id`; the manager step is then skipped). A
     * missing check-in and/or check-out (or a fixed time) for one scheduled working day, from the day itself up to
     * 3 working days after it; one per day; not over approved leave. Reason required.
     */
    public function store(SubmitCorrectionRequest $request, SubmitFingerprintCorrection $action): FingerprintCorrectionResource
    {
        $employee = $request->targetEmployee();
        abort_unless($employee instanceof Employee, 403);

        /** @status 201 */

        return new FingerprintCorrectionResource($action->handle(
            $this->user($request),
            $employee,
            $request->correctionDate(),
            $request->requestedIn(),
            $request->requestedOut(),
            $request->outNextDay(),
            $request->reason(),
        ));
    }

    /**
     * Show a fingerprint correction with its approval steps, timeline and the punches it added.
     */
    public function show(FingerprintCorrection $correction, ShowFingerprintCorrection $action): FingerprintCorrectionResource
    {
        // M-1 / A.18: hidden → 404, never a 403 that confirms it exists.
        abort_unless(Gate::allows('view', $correction), 404);

        return new FingerprintCorrectionResource($action->handle($correction));
    }

    /**
     * Withdraw a pending fingerprint correction.
     *
     * The employee or the submitter, while pending (422 once decided).
     */
    public function withdraw(WithdrawCorrectionRequest $request, FingerprintCorrection $correction, WithdrawFingerprintCorrection $action): FingerprintCorrectionResource
    {
        return new FingerprintCorrectionResource($action->handle($correction, $this->user($request), $request->reason()));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
