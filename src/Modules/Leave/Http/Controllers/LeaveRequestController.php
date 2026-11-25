<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\AddLeaveAttachment;
use Modules\Leave\Actions\CancelLeaveRequest;
use Modules\Leave\Actions\LeaveCalendar;
use Modules\Leave\Actions\ListLeaveRequests;
use Modules\Leave\Actions\ShortenLeaveRequest;
use Modules\Leave\Actions\ShowLeaveRequest;
use Modules\Leave\Actions\SubmitLeaveRequest;
use Modules\Leave\Actions\WithdrawLeaveRequest;
use Modules\Leave\Http\Requests\AddLeaveAttachmentRequest;
use Modules\Leave\Http\Requests\CancelLeaveRequestRequest;
use Modules\Leave\Http\Requests\LeaveCalendarRequest;
use Modules\Leave\Http\Requests\ListLeaveRequestsRequest;
use Modules\Leave\Http\Requests\ShortenLeaveRequestRequest;
use Modules\Leave\Http\Requests\SubmitLeaveRequestRequest;
use Modules\Leave\Http\Requests\WithdrawLeaveRequestRequest;
use Modules\Leave\Http\Resources\LeaveRequestResource;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Leave: requests
 */
final class LeaveRequestController
{
    /**
     * List leave requests.
     *
     * `leave.view_all` (hr, administration) sees all; others their own, those they submitted on behalf, and
     * those of their department subtree. Filters: employee, department (subtree), status, type, and a date
     * range (requests overlapping from–to). Newest first. Restricted-type reasons are hidden from managers (E5).
     */
    public function index(ListLeaveRequestsRequest $request, ListLeaveRequests $action): AnonymousResourceCollection
    {
        return LeaveRequestResource::collection($action->handle(
            $this->user($request),
            $request->optional('employee_id'),
            $request->optional('department_id'),
            $request->statusFilter(),
            $request->optional('leave_type_id'),
            $request->optional('from'),
            $request->optional('to'),
            $request->perPage(),
            $request->employmentType(),
        ));
    }

    /**
     * Submit a leave request.
     *
     * Same body as the quote, plus `reason` and `attachments[]` (multipart). For oneself; for staff of one's
     * department subtree (on behalf, D4: the manager step is skipped); or by HR (`leave.record_any_date`) for
     * another employee: RECORDED and approved immediately without an approval chain (timing rules skipped,
     * balance and eligibility still apply; audited). Runs under the employee's leave lock: every quote rule,
     * then the balance (422 `balance` when insufficient, R13). Maternity requires its document at submission;
     * sick reports may follow (HR's final approval waits for them, E5).
     */
    public function store(SubmitLeaveRequestRequest $request, SubmitLeaveRequest $action): LeaveRequestResource
    {
        /** @status 201 */
        return new LeaveRequestResource($action->handle(
            $this->user($request),
            Employee::query()->findOrFail($request->employeeId()),
            LeaveType::query()->findOrFail($request->string('leave_type_id')->toString()),
            $request->spec(),
            $request->optionalReason(),
            $request->uploadedFiles(),
        ));
    }

    /**
     * Show a leave request.
     *
     * The employee, the submitter, their department manager (subtree), `leave.view_all`, and the approvers of
     * its steps (e.g. a delegate). With counted days, attachments, approval steps and timeline.
     */
    public function show(LeaveRequest $leaveRequest, ShowLeaveRequest $action): LeaveRequestResource
    {
        // M-1 / A.18: a request the viewer may not see answers 404 (a 403 would confirm it exists).
        abort_unless(Gate::allows('view', $leaveRequest), 404);

        return new LeaveRequestResource($action->handle($leaveRequest));
    }

    /**
     * Withdraw a pending request.
     *
     * The employee or the submitter, while pending (R16). Its days are given back.
     */
    public function withdraw(WithdrawLeaveRequestRequest $request, LeaveRequest $leaveRequest, WithdrawLeaveRequest $action): LeaveRequestResource
    {
        return new LeaveRequestResource($action->handle($leaveRequest, $this->user($request), $request->optionalReason()));
    }

    /**
     * Cancel approved leave.
     *
     * Before its first day only (R16): by the employee, or by HR (`leave.record_any_date`). Its days are given
     * back and HR is notified. Pending requests are withdrawn instead; started leave can only be shortened by HR.
     */
    public function cancel(CancelLeaveRequestRequest $request, LeaveRequest $leaveRequest, CancelLeaveRequest $action): LeaveRequestResource
    {
        return new LeaveRequestResource($action->handle($leaveRequest, $this->user($request), $request->optionalReason()));
    }

    /**
     * Shorten approved leave.
     *
     * HR (`leave.record_any_date`), E11: new end date on or after the start and before the current end. H-21: only
     * days from today on can be given back (new end ≥ yesterday, else 422 on `ends_on`): refunding past days needs a
     * second person. The days after it are given back; the timeline records it. Extending = a new request.
     */
    public function shorten(ShortenLeaveRequestRequest $request, LeaveRequest $leaveRequest, ShortenLeaveRequest $action): LeaveRequestResource
    {
        return new LeaveRequestResource($action->handle($leaveRequest, $request->newEnd(), $this->user($request)));
    }

    /**
     * Add an attachment.
     *
     * The employee or the submitter while pending, or HR (`leave.record_any_date`) while pending or approved
     * (e.g. the medical report after submission, E5). Restricted for sick and maternity leave: managers cannot
     * open it. Returns the updated request (201) with its `attachments`.
     */
    public function attach(AddLeaveAttachmentRequest $request, LeaveRequest $leaveRequest, AddLeaveAttachment $action, ShowLeaveRequest $show): JsonResponse
    {
        $action->handle($leaveRequest, $request->uploadedFile(), $this->user($request));

        return (new LeaveRequestResource($show->handle($leaveRequest->refresh())))->response()->setStatusCode(201);
    }

    /**
     * Leave calendar.
     *
     * Department managers (their subtree, without themselves), HR and Administration (`leave.view_all`). Pending,
     * approved and completed leave with days between `from` and `to` (at most 93 days). Managers see restricted
     * types (sick, maternity) as "on leave": `leave_type` is null (E8).
     *
     * @response array{data: list<array{id: string, employee: array{id: string, employee_number: string, name: string, department: array{id: string, name: string}}, leave_type: array{id: string|null, code: string|null, name: string, unit: string}, status: string, starts_on: string, ends_on: string, day_part: string, starts_at: string|null, ends_at: string|null, days: list<array{date: string, part: string}>}>}
     */
    public function calendar(LeaveCalendarRequest $request, LeaveCalendar $action): JsonResponse
    {
        return response()->json(['data' => $action->handle(
            $this->user($request),
            $request->fromDate(),
            $request->toDate(),
            $request->departmentId(),
        )]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
