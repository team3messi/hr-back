<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * An accused party (1–5 per complaint): an employee, or a department as an entity. The level it forces is frozen at
 * filing; whether a user IS a party is checked live (ComplaintVisibility::isParty).
 *
 * @property string $id
 * @property string $complaint_id
 * @property ComplaintPartyType $party_type
 * @property string|null $employee_id
 * @property string|null $department_id
 * @property ComplaintLevel $forced_level
 * @property ForcedLevelReason $forced_reason
 * @property Carbon|null $created_at
 * @property-read Employee|null $employee
 * @property-read Department|null $department
 */
#[Fillable(['complaint_id', 'party_type', 'employee_id', 'department_id', 'forced_level', 'forced_reason', 'created_at'])]
final class ComplaintParty extends Model
{
    use HasUuids;

    public const ?string UPDATED_AT = null;

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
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

    protected function casts(): array
    {
        return [
            'party_type' => ComplaintPartyType::class,
            'forced_level' => ComplaintLevel::class,
            'forced_reason' => ForcedLevelReason::class,
        ];
    }
}
