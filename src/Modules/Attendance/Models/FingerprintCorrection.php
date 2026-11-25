<?php

declare(strict_types=1);

namespace Modules\Attendance\Models;

use Database\Factories\FingerprintCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Attendance\Actions\ApplyFingerprintCorrection;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Policies\FingerprintCorrectionPolicy;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;
use Modules\Workflow\Contracts\Approvable;
use Modules\Workflow\Contracts\SummarizesForInbox;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;

/**
 * A fingerprint-correction request (T7, A5): add a missing check-in and/or check-out, or fix a wrong time, for one
 * scheduled working day. Employee → department manager → HR on the approval engine (a manager may submit on
 * behalf, D4). On final approval the corrected punch(es) are added (source correction) and the punches they
 * supersede are voided (kept, flagged), then the day is recalculated.
 *
 * @property string $id
 * @property string $employee_id
 * @property Carbon $date
 * @property string|null $requested_in HH:MM[:SS]
 * @property string|null $requested_out HH:MM[:SS]
 * @property bool $requested_out_next_day night shift: the check-out is on the next calendar day
 * @property string $reason
 * @property CorrectionStatus $status
 * @property string|null $submitted_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 * @property-read User|null $submittedBy
 * @property-read ApprovalInstance|null $approvalInstance
 * @property-read Collection<int, AttendancePunch> $punches
 */
#[Fillable(['employee_id', 'date', 'requested_in', 'requested_out', 'requested_out_next_day', 'reason', 'status', 'submitted_by_user_id'])]
#[UseFactory(FingerprintCorrectionFactory::class)]
#[UsePolicy(FingerprintCorrectionPolicy::class)]
final class FingerprintCorrection extends Model implements Approvable, SummarizesForInbox
{
    use Auditable;

    /** @use HasFactory<FingerprintCorrectionFactory> */
    use HasFactory;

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

    /** @return MorphOne<ApprovalInstance, $this> */
    public function approvalInstance(): MorphOne
    {
        return $this->morphOne(ApprovalInstance::class, 'subject');
    }

    /** @return HasMany<AttendancePunch, $this> The punches added by this correction once approved. */
    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class)->orderBy('punched_at');
    }

    public function requesterEmployee(): Employee
    {
        return $this->employee;
    }

    public function requestType(): RequestType
    {
        return RequestType::FingerprintCorrection;
    }

    /** HR's final approval applies the correction (inside the engine's transaction). */
    public function onFinalApproval(object $instance): void
    {
        $instance = $this->approvalInstanceOf($instance);

        $finalStep = $instance->steps()
            ->where('status', StepStatus::Approved)
            ->reorder()
            ->orderByDesc('position')
            ->first();
        $approver = $finalStep?->decided_by_user_id === null ? null : User::query()->find($finalStep->decided_by_user_id);

        $this->forceFill(['status' => CorrectionStatus::Approved])->save();
        app(ApplyFingerprintCorrection::class)->handle($this, $approver);
    }

    public function onRejected(object $instance): void
    {
        $this->approvalInstanceOf($instance);
        $this->forceFill(['status' => CorrectionStatus::Rejected])->save();
    }

    /** Only a pending correction can be cancelled (withdrawn); otherwise the engine's transaction rolls back. */
    public function onCancelled(object $instance): void
    {
        $this->approvalInstanceOf($instance);

        if ($this->status !== CorrectionStatus::Pending) {
            throw ValidationException::withMessages(['request' => __('attendance_corrections.not_pending')]);
        }

        $this->forceFill(['status' => CorrectionStatus::Cancelled])->save();
    }

    /**
     * The employee, the submitter, attendance.view_all, a current manager of the employee (subtree), and anyone
     * who decided a step or may decide the pending one (e.g. a delegate).
     */
    public function isVisibleTo(User $user): bool
    {
        if ($user->employee_id === $this->employee_id
            || $user->id === $this->submitted_by_user_id
            || $user->can(Permission::AttendanceViewAll->value)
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
            throw new LogicException('Fingerprint corrections are decided by the approval engine only.');
        }

        return $instance;
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'requested_out_next_day' => 'boolean',
            'status' => CorrectionStatus::class,
        ];
    }

    /** @return list<string> */
    public static function inboxRelations(): array
    {
        return [];
    }

    /** Fingerprint corrections have no document number. */
    public function inboxReference(): ?string
    {
        return null;
    }

    /** "<date>: punch correction". */
    public function inboxTitle(?User $viewer): string
    {
        return __('workflow.inbox.correction', ['date' => $this->date->toDateString()]);
    }
}
