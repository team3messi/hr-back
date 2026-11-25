<?php

declare(strict_types=1);

namespace Modules\Memos\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;
use Modules\Memos\Actions\ConvertMemo;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Shared\Concerns\Auditable;
use Modules\Workflow\Contracts\Approvable;
use Modules\Workflow\Contracts\SummarizesForInbox;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;

/**
 * An electronic memo (مطالعة, §7) on the approval engine (department manager → Administration, decision #16).
 * On Administration's final approval it is CONVERTED (decision #17/#18): a leave memo into an APPROVED leave
 * request (Leave's record path: balance, eligibility and overlap still apply, a 422 rolls the approval back); a
 * problem memo into a tracked issue.
 *
 * @property string $id
 * @property string $number MM-YYYY-NNNN
 * @property string $employee_id
 * @property string|null $submitted_by_user_id
 * @property MemoType $type
 * @property string $subject
 * @property string $body
 * @property string|null $leave_type_id
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $starts_at
 * @property string|null $ends_at
 * @property MemoStatus $status
 * @property string|null $converted_leave_request_id
 * @property string|null $converted_issue_id
 * @property Carbon|null $created_at
 * @property-read Employee $employee
 * @property-read LeaveType|null $leaveType
 * @property-read ApprovalInstance|null $approvalInstance
 * @property-read Issue|null $issue
 */
#[Fillable(['number', 'employee_id', 'submitted_by_user_id', 'type', 'subject', 'body', 'leave_type_id', 'starts_on', 'ends_on', 'starts_at', 'ends_at', 'status', 'converted_leave_request_id', 'converted_issue_id'])]
final class Memo extends Model implements Approvable, HasAttachments, SummarizesForInbox
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return BelongsTo<Issue, $this> */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'converted_issue_id');
    }

    /** @return MorphOne<ApprovalInstance, $this> */
    public function approvalInstance(): MorphOne
    {
        return $this->morphOne(ApprovalInstance::class, 'subject');
    }

    /** @return MorphMany<RequestAttachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(RequestAttachment::class, 'attachable');
    }

    public function requesterEmployee(): Employee
    {
        return $this->employee;
    }

    public function requestType(): RequestType
    {
        return RequestType::Memo;
    }

    public function onFinalApproval(object $instance): void
    {
        $instance = $this->instanceOf($instance);

        if ($this->status !== MemoStatus::Pending) {
            throw ValidationException::withMessages(['request' => __('memos.not_pending')]);
        }

        $finalStep = $instance->steps()->where('status', StepStatus::Approved)->reorder()->orderByDesc('position')->first();
        $approver = $finalStep?->decided_by_user_id === null ? null : User::query()->find($finalStep->decided_by_user_id);

        if (! $approver instanceof User) {
            throw new LogicException("Memo {$this->id} was approved without a recorded approver.");
        }

        app(ConvertMemo::class)->handle($this, $approver);
    }

    public function onRejected(object $instance): void
    {
        $this->instanceOf($instance);
        $this->forceFill(['status' => MemoStatus::Rejected])->save();
    }

    public function onCancelled(object $instance): void
    {
        $this->instanceOf($instance);

        if ($this->status !== MemoStatus::Pending) {
            throw ValidationException::withMessages(['request' => __('memos.not_pending')]);
        }

        $this->forceFill(['status' => MemoStatus::Cancelled])->save();
    }

    public function attachmentOwner(): Employee
    {
        return $this->employee;
    }

    public function attachmentsVisibleTo(User $user): bool
    {
        return $this->isVisibleTo($user);
    }

    /** The employee, the submitter, memos.view_all, their current managers, and the engine's deciders. */
    public function isVisibleTo(User $user): bool
    {
        if ($user->employee_id === $this->employee_id
            || $user->id === $this->submitted_by_user_id
            || $user->can(Permission::MemosViewAll->value)
            || ($user->employee?->isManagerOf($this->employee) ?? false)) {
            return true;
        }

        $instance = $this->approvalInstance;

        if (! $instance instanceof ApprovalInstance) {
            return false;
        }

        $authority = app(StepAuthority::class);

        return $instance->steps->contains(fn (ApprovalInstanceStep $step): bool => $step->decided_by_user_id === $user->id
            || ($step->status === StepStatus::Pending && $authority->actingAs($user, $step) !== null));
    }

    public function awaitingLabel(): ?string
    {
        return $this->approvalInstance?->currentStep()?->translatedLabel();
    }

    private function instanceOf(object $instance): ApprovalInstance
    {
        if (! $instance instanceof ApprovalInstance) {
            throw new LogicException('Memos are decided by the approval engine only.');
        }

        return $instance;
    }

    protected function casts(): array
    {
        return [
            'type' => MemoType::class,
            'status' => MemoStatus::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** @return list<string> */
    public static function inboxRelations(): array
    {
        return [];
    }

    public function inboxReference(): string
    {
        return $this->number;
    }

    /** Its subject. */
    public function inboxTitle(?User $viewer): string
    {
        return $this->subject;
    }
}
