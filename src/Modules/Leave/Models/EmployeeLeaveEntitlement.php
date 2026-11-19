<?php

declare(strict_types=1);

namespace Modules\Leave\Models;

use Database\Factories\EmployeeLeaveEntitlementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * Per-employee entitlement override (R4), in effect from effective_from until the next override
 * of the same type.
 *
 * @property string $id
 * @property string $employee_id
 * @property string $leave_type_id
 * @property float $amount
 * @property Carbon $effective_from
 * @property string|null $reason
 * @property string|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property-read LeaveType $leaveType
 */
#[Fillable(['employee_id', 'leave_type_id', 'amount', 'effective_from', 'reason', 'created_by_user_id'])]
#[UseFactory(EmployeeLeaveEntitlementFactory::class)] final class EmployeeLeaveEntitlement extends Model
{
    use Auditable;

    /** @use HasFactory<EmployeeLeaveEntitlementFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'effective_from' => 'date',
        ];
    }
}
