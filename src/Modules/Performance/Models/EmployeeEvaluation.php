<?php

declare(strict_types=1);

namespace Modules\Performance\Models;

use Database\Factories\EmployeeEvaluationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Enums\PeriodType;

/**
 * One employee's evaluation form: monthly, or (V55) weekly / for chosen days. NOT Auditable: grades and comments may be seen only by the employee, their
 * manager(s) and Administration/HR (M3), and the audit log is readable by system_admin. Reopen / reassignment are
 * recorded on the row (and in the audit log as ids + reason only).
 *
 * @property string $id
 * @property string $cycle_id
 * @property string $employee_id
 * @property string $department_id snapshot: the department on the month's last day
 * @property string|null $evaluator_employee_id null = Administration evaluates (top-level manager)
 * @property bool $evaluated_by_administration
 * @property EvaluationStatus $status
 * @property PeriodType $period_type V55
 * @property Carbon|null $period_start null for a monthly form
 * @property Carbon|null $period_end
 * @property string|null $exclusion_reason
 * @property array<string, int|string>|null $attendance_snapshot
 * @property string|null $submitted_by_user_id
 * @property Carbon|null $submitted_at
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $acknowledgment_reminded_at
 * @property string|null $employee_comment
 * @property bool $is_objection
 * @property Carbon|null $commented_at
 * @property string|null $hr_response
 * @property string|null $hr_responded_by_user_id
 * @property Carbon|null $hr_responded_at
 * @property Carbon|null $reopened_at
 * @property string|null $reopened_by_user_id
 * @property string|null $reopen_reason
 * @property list<array{comment: string|null, is_objection: bool, commented_at: string|null, hr_response: string|null, hr_responded_by_user_id: string|null, hr_responded_at: string|null, reopened_at: string}>|null $comment_history earlier comments / HR responses, moved here on reopen
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PerformanceCycle $cycle
 * @property-read Employee $employee
 * @property-read Department $department
 * @property-read Employee|null $evaluator
 * @property-read User|null $hrRespondedBy
 * @property-read Collection<int, EmployeeEvaluationScore> $scores
 */
#[Fillable([
    'cycle_id', 'employee_id', 'department_id', 'evaluator_employee_id', 'evaluated_by_administration', 'status',
    'exclusion_reason', 'attendance_snapshot', 'submitted_by_user_id', 'submitted_at', 'acknowledged_at',
    'acknowledgment_reminded_at', 'employee_comment', 'is_objection', 'commented_at', 'hr_response',
    'hr_responded_by_user_id', 'hr_responded_at', 'reopened_at', 'reopened_by_user_id', 'reopen_reason',
    'comment_history', 'period_type', 'period_start', 'period_end',
])]
#[UseFactory(EmployeeEvaluationFactory::class)]
final class EmployeeEvaluation extends Model
{
    /** @use HasFactory<EmployeeEvaluationFactory> */
    use HasFactory;

    use HasUuids;

    /** @var array<string, mixed> */
    protected $attributes = ['period_type' => 'monthly'];

    /**
     * The monthly forms only (V55): what summaries, indicators and monthly monitoring count.
     *
     * @param  Builder<self>  $query
     */
    public function scopeMonthly(Builder $query): void
    {
        $query->where('employee_evaluations.period_type', PeriodType::Monthly->value);
    }

    public function isMonthly(): bool
    {
        return $this->period_type === PeriodType::Monthly;
    }

    /** @return BelongsTo<PerformanceCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(PerformanceCycle::class, 'cycle_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'evaluator_employee_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function hrRespondedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_responded_by_user_id');
    }

    /** @return HasMany<EmployeeEvaluationScore, $this> */
    public function scores(): HasMany
    {
        return $this->hasMany(EmployeeEvaluationScore::class, 'evaluation_id');
    }

    protected function casts(): array
    {
        return [
            'evaluated_by_administration' => 'boolean',
            'status' => EvaluationStatus::class,
            'period_type' => PeriodType::class,
            'period_start' => 'date',
            'period_end' => 'date',
            'attendance_snapshot' => 'array',
            'submitted_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'acknowledgment_reminded_at' => 'datetime',
            'is_objection' => 'boolean',
            'commented_at' => 'datetime',
            'hr_responded_at' => 'datetime',
            'reopened_at' => 'datetime',
            'comment_history' => 'array',
        ];
    }
}
