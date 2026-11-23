<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * A room of a department (docs/ROOMS_PLAN.md R1): a place for department custody. General rooms (meeting room,
 * kitchen, reception) belong to the HR department (`is_admin_hr`) and always have a responsible. Audited.
 *
 * @property string $id
 * @property string $department_id
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property string|null $code
 * @property bool $general
 * @property string|null $responsible_employee_id null = the department's custody follower, else its head (R2)
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Department $department
 * @property-read Employee|null $responsible
 */
#[Fillable(['department_id', 'name_ar', 'name_en', 'code', 'general', 'responsible_employee_id', 'is_active'])]
final class Room extends Model
{
    use Auditable;
    use HasTranslatedName;
    use HasUuids;

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'responsible_employee_id')->withTrashed();
    }

    /**
     * R2: the employee responsible for the room: its own responsible, else the department's custody follower, else the
     * department's head; null when none of them is set.
     */
    public function responsibleEmployeeId(): ?string
    {
        if ($this->responsible_employee_id !== null) {
            return $this->responsible_employee_id;
        }

        $follower = DepartmentCustodyFollower::query()->where('department_id', $this->department_id)->value('employee_id');

        if (is_string($follower)) {
            return $follower;
        }

        $head = Department::query()->whereKey($this->department_id)->value('manager_employee_id');

        return is_string($head) ? $head : null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['general' => 'boolean', 'is_active' => 'boolean'];
    }
}
