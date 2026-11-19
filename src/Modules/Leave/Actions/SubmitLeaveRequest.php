<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Events\LeaveRecorded;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\LeaveLock;
use Modules\Leave\Services\LeaveQuote;
use Modules\Leave\Services\LeaveSpec;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Workflow\Services\ApprovalEngine;
use Throwable;

/**
 * Submits a leave request, under the employee's leave lock (no double-spending):
 *  - every rule of LeaveRules (422), then the balance as earned by the leave date (422 when insufficient, R13);
 *  - an attachment is required at submission when the type always requires one (threshold 0, maternity E11);
 *    otherwise it may follow (sick: HR's final approval waits for it, E5);
 *  - the request and one row per counted day are written (a unique index backs the overlap check);
 *  - own request or a manager on behalf (D4): the approval engine starts (the manager step is skipped for a
 *    manager submitting on behalf);
 *  - HR RECORDING (leave.record_any_date, for another employee), or $recordApproved = true (a leave MEMO approved by
 *    Administration, Phase 7 G6): approved immediately without a chain, timing
 *    rules skipped (balance and eligibility still apply), audited as leave_recorded, LeaveRecorded dispatched.
 */
final readonly class SubmitLeaveRequest
{
    public function __construct(
        private LeaveLock $lock,
        private QuoteLeave $quotes,
        private ApprovalEngine $engine,
        private AttachmentStore $attachments,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     * @param  bool  $recordApproved  force the recording path (only for an already-approved leave memo; the caller authorizes)
     */
    public function handle(User $submitter, Employee $employee, LeaveType $type, LeaveSpec $spec, ?string $reason, array $files, bool $recordApproved = false): LeaveRequest
    {
        $recording = $recordApproved
            || ($submitter->employee_id !== $employee->id && $submitter->can(Permission::LeaveRecordAnyDate->value));
        $stored = [];

        try {
            $request = DB::transaction(function () use ($submitter, $employee, $type, $spec, $reason, $files, $recording, &$stored): LeaveRequest {
                $this->lock->forEmployee($employee->id);

                $quote = $this->quotes->handle($employee, $type, $spec, anyDate: $recording);

                if (! $quote->sufficient()) {
                    throw ValidationException::withMessages(['balance' => __('leave.insufficient_balance')]);
                }

                if ($files === [] && $type->attachment_required_over !== null && $type->attachment_required_over <= 0.0) {
                    throw ValidationException::withMessages(['attachments' => __('leave.attachment_required_at_submission')]);
                }

                $request = $this->insert($submitter, $employee, $type, $quote, $reason, $recording);

                foreach ($files as $file) {
                    $stored[] = $this->attachments->store($request, $file, $submitter, $type->attachment_restricted)->file_path;
                }

                if ($recording) {
                    $this->record($request, $submitter);
                } else {
                    $this->engine->submit($request, $submitter);
                }

                return $request;
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk(AttachmentStore::DISK)->delete($path);
            }

            if ($e instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['starts_on' => __('leave.overlap_concurrent')]);
            }

            throw $e;
        }

        return $request->refresh()->load(ShowLeaveRequest::RELATIONS);
    }

    private function insert(User $submitter, Employee $employee, LeaveType $type, LeaveQuote $quote, ?string $reason, bool $recording): LeaveRequest
    {
        $request = LeaveRequest::query()->create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'starts_on' => $quote->startsOn->toDateString(),
            'ends_on' => $quote->endsOn->toDateString(),
            'day_part' => $type->isHourly() ? DayPart::Hours : DayPart::Full,
            'starts_at' => $quote->count->startsAt?->format('H:i'),
            'ends_at' => $quote->count->endsAt?->format('H:i'),
            'amount' => round($quote->count->total, 2),
            'reason' => $reason,
            'status' => $recording ? LeaveRequestStatus::Approved : LeaveRequestStatus::Pending,
            'submitted_by_user_id' => $submitter->id,
            'recorded_by_hr' => $recording,
        ]);

        foreach ($quote->count->days as $day) {
            LeaveRequestDay::query()->create([
                'leave_request_id' => $request->id,
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'date' => $day->date->toDateString(),
                'year' => $day->date->year,
                'month' => $day->date->month,
                'part' => $day->part,
                'amount' => $day->amount,
                'is_active' => true,
            ]);
        }

        return $request;
    }

    private function record(LeaveRequest $request, User $hr): void
    {
        $this->audit->record(AuditAction::LeaveRecorded, $request, new: [
            'employee_id' => $request->employee_id,
            'leave_type_id' => $request->leave_type_id,
            'starts_on' => $request->starts_on->toDateString(),
            'ends_on' => $request->ends_on->toDateString(),
            'amount' => $request->amount,
        ], actorUserId: $hr->id);

        $documentTypeId = $request->leaveType->attachment_document_type_id;

        if ($documentTypeId !== null) {
            foreach ($request->attachments()->get() as $attachment) {
                $this->attachments->copyToEmployeeDocuments($attachment, $documentTypeId, $hr->id);
            }
        }

        $id = $request->id;
        DB::afterCommit(fn () => Event::dispatch(new LeaveRecorded($id)));
    }
}
