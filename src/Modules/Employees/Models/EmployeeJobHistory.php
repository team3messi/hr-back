<?php

declare(strict_types=1);

namespace Modules\Employees\Models;

use Database\Factories\EmployeeJobHistoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Enums\EmploymentType;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

/**
 * One period of an employee in a department with a job title and an employment type. The current period
 * has ended_on = null. The employment type of a date (e.g. trainee converted to permanent) comes from here.
 *
 * @property string $id
 * @property string $employee_id
 * @property string $department_id
 * @property string $job_title_id
 * @property EmploymentType $employment_type
 * @property Carbon $started_on
 * @property Carbon|null $ended_on
 * @property string|null $changed_by_user_id
 */
#[Table('employee_job_history')]
#[Fillable(['employee_id', 'department_id', 'job_title_id', 'employment_type', 'started_on', 'ended_on', 'changed_by_user_id'])]
#[UseFactory(EmployeeJobHistoryFactory::class)]
final class EmployeeJobHistory extends Model
{
    /** @use HasFactory<EmployeeJobHistoryFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<JobTitle, $this> */
    public function jobTitle(): BelongsTo
    {
        return $this->belongsTo(JobTitle::class);
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'employment_type' => EmploymentType::class,
            'started_on' => 'date',
            'ended_on' => 'date',
        ];
    }
}
