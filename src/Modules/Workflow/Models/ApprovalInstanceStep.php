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
use Modules\Organization\Models\Department;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\StepStatus;

/**
 * Snapshot of a chain step inside one request, with the resolved approver and the decision.
 * Exactly one of assigned_employee_id (a manager) or assigned_role is set while the step is pending.
 *
 * @property string $id
 * @property string $approval_instance_id
 * @property int $position
 * @property ApproverKind $approver_kind
 * @property string|null $approver_role
 * @property string $label_ar
 * @property string|null $label_en
 * @property int|null $reminder_after_working_days
 * @property int|null $escalate_after_working_days
 * @property StepStatus $status
 * @property string|null $assigned_employee_id
 * @property string|null $assigned_role
 * @property string|null $assigned_department_id
 * @property int $escalation_level
 * @property Carbon|null $activated_at
 * @property Carbon|null $remind_at
 * @property Carbon|null $escalate_at
 * @property Carbon|null $reminded_at
 * @property string|null $decided_by_user_id
 * @property string|null $on_behalf_of_employee_id
 * @property string|null $note
 * @property Carbon|null $decided_at
 * @property string|null $skip_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ApprovalInstance $instance
 * @property-read Employee|null $assignedEmployee
 * @property-read Department|null $assignedDepartment
 * @property-read User|null $decidedBy
 * @property-read Employee|null $onBehalfOf
 */
#[Fillable([
    'approval_instance_id', 'position', 'approver_kind', 'approver_role', 'label_ar', 'label_en',
    'reminder_after_working_days', 'escalate_after_working_days', 'status', 'assigned_employee_id', 'assigned_role',
    'assigned_department_id', 'escalation_level', 'activated_at', 'remind_at', 'escalate_at', 'reminded_at',
    'decided_by_user_id', 'on_behalf_of_employee_id', 'note', 'decided_at', 'skip_reason',
])]
final class ApprovalInstanceStep extends Model
{
    use HasUuids;

    /** @return BelongsTo<ApprovalInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ApprovalInstance::class, 'approval_instance_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function assignedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function assignedDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'assigned_department_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'on_behalf_of_employee_id');
    }

    public function translatedLabel(): string
    {
        return app()->getLocale() === 'en' && is_string($this->label_en) && $this->label_en !== '' ? $this->label_en : $this->label_ar;
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'approver_kind' => ApproverKind::class,
            'reminder_after_working_days' => 'integer',
            'escalate_after_working_days' => 'integer',
            'status' => StepStatus::class,
            'escalation_level' => 'integer',
            'activated_at' => 'datetime',
            'remind_at' => 'datetime',
            'escalate_at' => 'datetime',
            'reminded_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }
}
