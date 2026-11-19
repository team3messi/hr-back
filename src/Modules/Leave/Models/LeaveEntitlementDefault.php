<?php

declare(strict_types=1);

namespace Modules\Leave\Models;

use Database\Factories\LeaveEntitlementDefaultFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Employees\Enums\EmploymentType;
use Modules\Shared\Concerns\Auditable;

/**
 * Eligibility and default entitlement of a leave type for one employment type (R4, D8, I2): days per
 * year, or minutes per month for hourly leave (null = no balance, e.g. unpaid / maternity). Amounts are
 * pro-rated by the employee's schedule at runtime (I3).
 *
 * @property string $id
 * @property string $leave_type_id
 * @property EmploymentType $employment_type
 * @property bool $is_eligible
 * @property float|null $amount
 */
#[Fillable(['leave_type_id', 'employment_type', 'is_eligible', 'amount'])]
#[UseFactory(LeaveEntitlementDefaultFactory::class)] final class LeaveEntitlementDefault extends Model
{
    use Auditable;

    /** @use HasFactory<LeaveEntitlementDefaultFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    protected function casts(): array
    {
        return [
            'employment_type' => EmploymentType::class,
            'is_eligible' => 'boolean',
            'amount' => 'float',
        ];
    }
}
