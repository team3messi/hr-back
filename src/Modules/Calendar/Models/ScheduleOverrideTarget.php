<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * Exactly one of department_id / employee_id is set (enforced by a CHECK constraint).
 *
 * @property string $id
 * @property string $schedule_override_id
 * @property string|null $department_id
 * @property string|null $employee_id
 */
#[Fillable(['schedule_override_id', 'department_id', 'employee_id'])]
final class ScheduleOverrideTarget extends Model
{
    use HasUuids;

    /** @return BelongsTo<ScheduleOverride, $this> */
    public function override(): BelongsTo
    {
        return $this->belongsTo(ScheduleOverride::class, 'schedule_override_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
