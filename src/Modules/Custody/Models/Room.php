<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * A room of a department (RM-R1): a place for department custody. General rooms (meeting room,
 * kitchen, reception) belong to the HR department (`is_admin_hr`). A room has no responsible of its own: its
 * department's head is. Audited.
 *
 * @property string $id
 * @property string $department_id
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property string|null $code
 * @property bool $general
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Department $department
 * @property-read Collection<int, Employee> $members
 */
#[Fillable(['department_id', 'name_ar', 'name_en', 'code', 'general', 'is_active'])]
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

    /**
     * The employees whose room this is (R8): active ones only.
     *
     * @return HasMany<Employee, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(Employee::class, 'room_id')->where('status', EmployeeStatus::Active)->orderBy('full_name_ar');
    }

    /** The employee in charge of the room: its department's head; null when the department has none. */
    public function headEmployeeId(): ?string
    {
        $head = Department::query()->whereKey($this->department_id)->value('manager_employee_id');

        return is_string($head) ? $head : null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['general' => 'boolean', 'is_active' => 'boolean'];
    }
}
