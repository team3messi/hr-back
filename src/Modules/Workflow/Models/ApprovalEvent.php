<?php

declare(strict_types=1);

namespace Modules\Workflow\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Workflow\Enums\ApprovalEventType;

/**
 * Append-only request timeline (a database trigger blocks UPDATE and DELETE).
 *
 * @property string $id
 * @property string $approval_instance_id
 * @property string|null $approval_instance_step_id
 * @property ApprovalEventType $type
 * @property string|null $actor_user_id null = system
 * @property string|null $on_behalf_of_employee_id
 * @property string|null $from_employee_id
 * @property string|null $to_employee_id
 * @property string|null $note
 * @property array<string, mixed>|null $meta
 * @property Carbon $occurred_at
 * @property-read ApprovalInstance $instance
 * @property-read ApprovalInstanceStep|null $step
 * @property-read User|null $actor
 */
#[Fillable([
    'approval_instance_id', 'approval_instance_step_id', 'type', 'actor_user_id', 'on_behalf_of_employee_id',
    'from_employee_id', 'to_employee_id', 'note', 'meta', 'occurred_at',
])]
final class ApprovalEvent extends Model
{
    use HasUuids;

    public $timestamps = false;

    /** @return BelongsTo<ApprovalInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ApprovalInstance::class, 'approval_instance_id');
    }

    /** @return BelongsTo<ApprovalInstanceStep, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(ApprovalInstanceStep::class, 'approval_instance_step_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'on_behalf_of_employee_id')->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function fromEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_employee_id')->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function toEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_employee_id')->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'type' => ApprovalEventType::class,
            'meta' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
