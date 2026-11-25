<?php

declare(strict_types=1);

namespace Modules\Requests\Models;

use Database\Factories\AdministrativeNeedFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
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
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Shared\Concerns\Auditable;
use Modules\Workflow\Contracts\Approvable;
use Modules\Workflow\Contracts\SummarizesForInbox;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;

/**
 * An administrative need (D10, E9): Employee → department manager → Administration. It goes through the
 * approval engine: Administration's final approval COMPLETES it (the approval note becomes the completion
 * note); a rejection (reason required) ends it; the requester or the submitter can withdraw it while pending.
 *
 * @property string $id
 * @property string $employee_id
 * @property string $title
 * @property string $description
 * @property AdministrativeNeedStatus $status
 * @property string|null $completion_note
 * @property string|null $completed_by_user_id
 * @property Carbon|null $completed_at
 * @property string|null $submitted_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 * @property-read ApprovalInstance|null $approvalInstance
 * @property-read Collection<int, RequestAttachment> $attachments
 */
#[Fillable(['employee_id', 'title', 'description', 'status', 'completion_note', 'completed_by_user_id', 'completed_at', 'submitted_by_user_id'])]
#[UseFactory(AdministrativeNeedFactory::class)]
final class AdministrativeNeed extends Model implements Approvable, HasAttachments, SummarizesForInbox
{
    use Auditable;

    /** @use HasFactory<AdministrativeNeedFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return MorphOne<ApprovalInstance, $this> */
    public function approvalInstance(): MorphOne
    {
        return $this->morphOne(ApprovalInstance::class, 'subject');
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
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
        return RequestType::AdministrativeNeed;
    }

    /** Administration's final approval completes the need; its approval note is the completion note. */
    public function onFinalApproval(object $instance): void
    {
        $finalStep = $this->approvalInstanceOf($instance)->steps()
            ->where('status', StepStatus::Approved)
            ->reorder()
            ->orderByDesc('position')
            ->first();

        $this->forceFill([
            'status' => AdministrativeNeedStatus::Completed,
            'completion_note' => $finalStep?->note,
            'completed_by_user_id' => $finalStep?->decided_by_user_id,
            'completed_at' => now(),
        ])->save();
    }

    public function onRejected(object $instance): void
    {
        $this->approvalInstanceOf($instance);
        $this->forceFill(['status' => AdministrativeNeedStatus::Rejected])->save();
    }

    /**
     * Only a PENDING need can be cancelled (withdrawn). Defence in depth against a stale withdraw racing the
     * final approval: the exception rolls the engine's transaction back, so a completed need stays completed.
     */
    public function onCancelled(object $instance): void
    {
        $this->approvalInstanceOf($instance);

        if ($this->status !== AdministrativeNeedStatus::Pending) {
            throw ValidationException::withMessages(['request' => __('requests.not_pending')]);
        }

        $this->forceFill(['status' => AdministrativeNeedStatus::Cancelled])->save();
    }

    public function attachmentOwner(): Employee
    {
        return $this->employee;
    }

    public function attachmentsVisibleTo(User $user): bool
    {
        return $this->isVisibleTo($user);
    }

    /**
     * The requester, the submitter, requests.view_all (HR, Administration), a current manager of the
     * requester (subtree), and anyone who decided a step or may decide the pending one (e.g. a delegate).
     */
    public function isVisibleTo(User $user): bool
    {
        if ($user->employee_id === $this->employee_id
            || $user->id === $this->submitted_by_user_id
            || $user->can(Permission::RequestsViewAll->value)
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

    /** The label of the step waiting for a decision (e.g. "Awaiting department manager"), or null. */
    public function awaitingLabel(): ?string
    {
        return $this->approvalInstance?->currentStep()?->translatedLabel();
    }

    private function approvalInstanceOf(object $instance): ApprovalInstance
    {
        if (! $instance instanceof ApprovalInstance) {
            throw new LogicException('Administrative needs are decided by the approval engine only.');
        }

        return $instance;
    }

    protected function casts(): array
    {
        return [
            'status' => AdministrativeNeedStatus::class,
            'completed_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    public static function inboxRelations(): array
    {
        return [];
    }

    /** Administrative needs have no document number. */
    public function inboxReference(): ?string
    {
        return null;
    }

    /** Its title. */
    public function inboxTitle(?User $viewer): string
    {
        return $this->title;
    }
}
