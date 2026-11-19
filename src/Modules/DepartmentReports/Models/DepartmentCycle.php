<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Performance\Models\PerformanceCycle;

/**
 * One department's duty in a monthly cycle (M1): its manager's evaluations (forms they evaluate) and the department
 * report. Complete only when BOTH are done; flagged Late at the escalation day if not (kept even when done later, M8).
 *
 * @property string $id
 * @property string $cycle_id
 * @property string $department_id
 * @property string|null $manager_employee_id snapshot at opening
 * @property int $evaluations_total
 * @property int $evaluations_submitted
 * @property Carbon|null $report_submitted_at
 * @property Carbon|null $completed_at
 * @property bool $is_late
 * @property Carbon|null $late_flagged_at
 * @property Carbon|null $last_reminded_on
 * @property-read PerformanceCycle $cycle
 * @property-read Department $department
 * @property-read Employee|null $manager
 */
#[Fillable([
    'cycle_id', 'department_id', 'manager_employee_id', 'evaluations_total', 'evaluations_submitted',
    'report_submitted_at', 'completed_at', 'is_late', 'late_flagged_at', 'last_reminded_on',
])]
final class DepartmentCycle extends Model
{
    use HasUuids;

    /** @return BelongsTo<PerformanceCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(PerformanceCycle::class, 'cycle_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'manager_employee_id')->withTrashed();
    }

    public function report(): ?DepartmentReport
    {
        return DepartmentReport::query()->where('cycle_id', $this->cycle_id)->where('department_id', $this->department_id)->first();
    }

    public function isComplete(): bool
    {
        return $this->completed_at !== null;
    }

    protected function casts(): array
    {
        return [
            'evaluations_total' => 'integer',
            'evaluations_submitted' => 'integer',
            'report_submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'is_late' => 'boolean',
            'late_flagged_at' => 'datetime',
            'last_reminded_on' => 'date',
        ];
    }
}
