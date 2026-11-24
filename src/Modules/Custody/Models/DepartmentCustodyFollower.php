<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Database\Factories\DepartmentCustodyFollowerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;

/**
 * The department's custody follow-up person (K7): one at a time, appointed by the department manager; counts the
 * shared custody. History is in the audit log.
 *
 * @property string $id
 * @property string $department_id
 * @property string $employee_id
 * @property string|null $appointed_by_user_id
 * @property Carbon $appointed_at
 * @property-read Employee $employee
 * @property-read Department $department
 */
#[Fillable(['department_id', 'employee_id', 'appointed_by_user_id', 'appointed_at'])]
#[UseFactory(DepartmentCustodyFollowerFactory::class)]
final class DepartmentCustodyFollower extends Model
{
    use Auditable;

    /** @use HasFactory<DepartmentCustodyFollowerFactory> */
    use HasFactory;

    use HasUuids;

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

    /** @return BelongsTo<User, $this> */
    public function appointedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'appointed_by_user_id');
    }

    protected function casts(): array
    {
        return ['appointed_at' => 'datetime'];
    }
}
