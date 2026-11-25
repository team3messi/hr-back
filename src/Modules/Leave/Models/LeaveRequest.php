<?php

declare(strict_types=1);

namespace Modules\Leave\Models;

use Carbon\CarbonInterface;
use Database\Factories\LeaveRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;
use Modules\Workflow\Contracts\Approvable;
use Modules\Workflow\Contracts\SummarizesForInbox;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;

/**
 * A leave request. Its counted days (leave_request_days) are the source of truth for consumption: active
 * days of pending requests reserve balance, of approved / completed requests consume it; rejecting,
 * withdrawing, cancelling or shortening deactivates days (the refund).
 *
 * Normal requests go through the approval engine (manager → HR, R15). HR-recorded leave is approved at once
 * without an approval instance (recorded_by_hr).
 *
 * Engine hooks run inside the engine's transaction and never take the employee's leave lock (lock order:
 * leave lock → instance lock in this module, instance lock only in the engine), so they cannot deadlock.
 *
 * @property string $id
 * @property string $employee_id
 * @property string $leave_type_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property DayPart $day_part
 * @property string|null $starts_at
 * @property string|null $ends_at
 * @property float $amount
 * @property string|null $reason
 * @property LeaveRequestStatus $status
 * @property string|null $submitted_by_user_id
 * @property bool $recorded_by_hr
 * @property Carbon|null $original_ends_on
 * @property Carbon|null $created_at
 * @property-read LeaveType $leaveType
 * @property-read Employee $employee
 * @property-read ApprovalInstance|null $approvalInstance
 */
#[Fillable([
    'employee_id', 'leave_type_id', 'starts_on', 'ends_on', 'day_part', 'starts_at', 'ends_at', 'amount',
    'reason', 'status', 'submitted_by_user_id', 'recorded_by_hr', 'original_ends_on',
])]
#[UseFactory(LeaveRequestFactory::class)]
final class LeaveRequest extends Model implements Approvable, HasAttachments, SummarizesForInbox
{
    /** @use HasFactory<LeaveRequestFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return HasMany<LeaveRequestDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(LeaveRequestDay::class)->orderBy('date');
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

    public function isPending(): bool
    {
        return $this->status === LeaveRequestStatus::Pending;
    }

    /** A supporting document is required when the request is longer than the type's threshold (0 = always). */
    public function requiresAttachment(): bool
    {
        $threshold = $this->leaveType->attachment_required_over;

        return $threshold !== null && round($this->amount, 2) > $threshold;
    }

    public function isMissingRequiredAttachment(): bool
    {
        return $this->requiresAttachment() && ! $this->attachments()->exists();
    }

    /**
     * Deactivates (refunds) the active days, optionally only those after $after or on the given dates.
     * Keeps the request amount equal to its active days. Returns the refunded days.
     *
     * @param  list<string>|null  $dates  Y-m-d
     * @return list<LeaveRequestDay>
     */
    public function refundDays(?CarbonInterface $after = null, ?array $dates = null): array
    {
        $afterDay = $after?->format('Y-m-d');

        $refunded = $this->days()
            ->where('is_active', true)
            ->when($afterDay !== null, fn ($query) => $query->whereDate('date', '>', $afterDay))
            ->when($dates !== null, fn ($query) => $query->whereIn('date', $dates ?? []))
            ->get()
            ->all();

        if ($refunded === []) {
            return [];
        }

        LeaveRequestDay::query()->whereKey(array_map(fn (LeaveRequestDay $d): string => $d->id, $refunded))->update(['is_active' => false]);

        if ($dates !== null || $after !== null) {
            $remaining = $this->days()->where('is_active', true)->get()->sum(fn (LeaveRequestDay $d): float => $d->amount);
            $this->forceFill(['amount' => round($remaining, 2)])->save();
        }

        return array_values($refunded);
    }

    // ----- Approvable -----

    public function requesterEmployee(): Employee
    {
        return $this->employee;
    }

    public function requestType(): RequestType
    {
        return RequestType::Leave;
    }

    /**
     * HR's final approval (R15). E5: refused (422, rolls the decision back) while a required attachment
     * (medical report) is missing. D5: the attachments are then copied to the employee's documents when the
     * type has a document type.
     */
    public function onFinalApproval(object $instance): void
    {
        $instance = $this->instanceOf($instance);

        if (! $this->isPending()) {
            throw ValidationException::withMessages(['request' => __('leave.not_pending')]);
        }

        if ($this->isMissingRequiredAttachment()) {
            throw ValidationException::withMessages(['attachment' => __('leave.attachment_missing_for_approval')]);
        }

        $this->forceFill(['status' => LeaveRequestStatus::Approved])->save();

        $documentTypeId = $this->leaveType->attachmentCopyTypeId();

        if ($documentTypeId !== null) {
            $approverId = $instance->steps()->where('status', StepStatus::Approved)->reorder()->orderByDesc('position')->value('decided_by_user_id');
            $store = app(AttachmentStore::class);

            foreach ($this->attachments()->get() as $attachment) {
                $store->copyToEmployeeDocuments($attachment, $documentTypeId, is_string($approverId) ? $approverId : null);
            }
        }
    }

    public function onRejected(object $instance): void
    {
        $this->instanceOf($instance);
        $this->forceFill(['status' => LeaveRequestStatus::Rejected])->save();
        $this->refundDays();
    }

    /** Withdrawn while pending, cancelled while approved (R16), or cancelled at termination (E6): every day is refunded. */
    public function onCancelled(object $instance): void
    {
        $this->instanceOf($instance);

        if (! in_array($this->status, [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved], true)) {
            throw ValidationException::withMessages(['request' => __('leave.not_cancellable')]);
        }

        $this->forceFill(['status' => LeaveRequestStatus::Cancelled])->save();
        $this->refundDays();
    }

    // ----- HasAttachments -----

    public function attachmentOwner(): Employee
    {
        return $this->employee;
    }

    public function attachmentsVisibleTo(User $user): bool
    {
        return $this->isVisibleTo($user);
    }

    // ----- Visibility -----

    /**
     * The employee, the submitter, leave.view_all (HR, Administration), a current manager of the employee
     * (subtree), and anyone who decided a step or may decide the pending one (e.g. a delegate).
     */
    public function isVisibleTo(User $user): bool
    {
        if ($user->employee_id === $this->employee_id
            || $user->id === $this->submitted_by_user_id
            || $user->can(Permission::LeaveViewAll->value)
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

    /** E5: the reason of a restricted (medical) type is only for the employee and leave.view_all. */
    public function reasonVisibleTo(?User $user): bool
    {
        return $this->leaveType->visibleTo($user, $this->employee_id);
    }

    /**
     * H-17 / P-B09: the same people see a restricted type itself and the other approvers' notes; everyone else
     * sees "leave".
     */
    public function typeVisibleTo(?User $user): bool
    {
        return $this->leaveType->visibleTo($user, $this->employee_id);
    }

    private function instanceOf(object $instance): ApprovalInstance
    {
        if (! $instance instanceof ApprovalInstance) {
            throw new LogicException('Leave requests are decided by the approval engine only.');
        }

        return $instance;
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'day_part' => DayPart::class,
            'amount' => 'float',
            'status' => LeaveRequestStatus::class,
            'recorded_by_hr' => 'boolean',
            'original_ends_on' => 'date',
        ];
    }

    /** @return list<string> */
    public static function inboxRelations(): array
    {
        return ['leaveType'];
    }

    /** Leave requests have no document number. */
    public function inboxReference(): ?string
    {
        return null;
    }

    /** "<type>: 3 days, 2026-12-01 → 2026-12-03"; hourly "<type>: 1:30 hours, 2026-12-01"; a restricted type as "Leave" (H-17). */
    public function inboxTitle(?User $viewer): string
    {
        $type = $this->leaveType->shapeFor($this->leaveType->visibleTo($viewer, $this->employee_id))['name'];

        if ($this->leaveType->isHourly()) {
            $minutes = (int) round($this->amount);

            return __('workflow.inbox.leave_hours', ['type' => $type, 'duration' => sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60), 'date' => $this->starts_on->toDateString()]);
        }

        $days = rtrim(rtrim(number_format($this->amount, 2, '.', ''), '0'), '.');

        return __($days === '1' ? 'workflow.inbox.leave_one_day' : 'workflow.inbox.leave_days', [
            'type' => $type, 'days' => $days, 'from' => $this->starts_on->toDateString(), 'to' => $this->ends_on->toDateString(),
        ]);
    }
}
