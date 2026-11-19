<?php

declare(strict_types=1);

namespace Modules\Workflow\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;

/**
 * One request going through its approval chain. Created only by ApprovalEngine::submit().
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property RequestType $request_type
 * @property string|null $approval_chain_id
 * @property string $requester_employee_id
 * @property string|null $submitted_by_user_id
 * @property InstanceStatus $status
 * @property int|null $current_position
 * @property Carbon $submitted_at
 * @property Carbon|null $finished_at
 * @property string|null $cancelled_by_user_id
 * @property string|null $cancel_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $subject
 * @property-read Employee $requester
 * @property-read User|null $submitter
 * @property-read Collection<int, ApprovalInstanceStep> $steps
 * @property-read Collection<int, ApprovalEvent> $events
 */
#[Fillable([
    'subject_type', 'subject_id', 'request_type', 'approval_chain_id', 'requester_employee_id', 'submitted_by_user_id',
    'status', 'current_position', 'submitted_at', 'finished_at', 'cancelled_by_user_id', 'cancel_reason',
])]
final class ApprovalInstance extends Model
{
    use HasUuids;

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<Employee, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requester_employee_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return HasMany<ApprovalInstanceStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalInstanceStep::class)->orderBy('position');
    }

    /** @return HasMany<ApprovalEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ApprovalEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** The step waiting for a decision, if any. */
    public function currentStep(): ?ApprovalInstanceStep
    {
        return $this->steps->first(fn (ApprovalInstanceStep $step): bool => $step->status === StepStatus::Pending);
    }

    protected function casts(): array
    {
        return [
            'request_type' => RequestType::class,
            'status' => InstanceStatus::class,
            'current_position' => 'integer',
            'submitted_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
