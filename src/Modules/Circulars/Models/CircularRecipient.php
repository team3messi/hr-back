<?php

declare(strict_types=1);

namespace Modules\Circulars\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * One recipient of a circular, frozen at publication (department = their department then, for the monthly report).
 *
 * @property string $id
 * @property string $circular_id
 * @property string $employee_id
 * @property string|null $department_id
 * @property Carbon|null $read_at
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $last_reminded_at
 * @property-read Circular $circular
 * @property-read Employee $employee
 * @property-read Department|null $department
 */
#[Fillable(['circular_id', 'employee_id', 'department_id', 'read_at', 'acknowledged_at', 'last_reminded_at'])]
final class CircularRecipient extends Model
{
    use HasUuids;

    /** @return BelongsTo<Circular, $this> */
    public function circular(): BelongsTo
    {
        return $this->belongsTo(Circular::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<Department, $this> the recipient's department at publication */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'last_reminded_at' => 'datetime',
        ];
    }
}
