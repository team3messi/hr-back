<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Database\Factories\ScheduleAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;

/**
 * Assigns a schedule to the company, a department or an employee for a date range.
 * effective_to = null means open-ended.
 *
 * @property string $id
 * @property string $work_schedule_id
 * @property AssignmentScope $scope
 * @property string|null $department_id
 * @property string|null $employee_id
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property-read WorkSchedule $schedule
 */
#[Fillable(['work_schedule_id', 'scope', 'department_id', 'employee_id', 'effective_from', 'effective_to'])]
#[UseFactory(ScheduleAssignmentFactory::class)]
final class ScheduleAssignment extends Model
{
    use Auditable;

    /** @use HasFactory<ScheduleAssignmentFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<WorkSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class, 'work_schedule_id');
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

    /**
     * Assignments in effect on the date (Y-m-d).
     *
     * @param  Builder<self>  $query
     */
    public function scopeCoveringDate(Builder $query, string $date): void
    {
        $query->whereDate('effective_from', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date));
    }

    /**
     * Assignments whose effective range intersects [$from, $to] ($to = null: open-ended).
     *
     * @param  Builder<self>  $query
     */
    public function scopeOverlapping(Builder $query, string $from, ?string $to): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from));

        if ($to !== null) {
            $query->whereDate('effective_from', '<=', $to);
        }
    }

    protected function casts(): array
    {
        return [
            'scope' => AssignmentScope::class,
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }
}
