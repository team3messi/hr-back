<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Modules\Employees\Models\Employee;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\EntitlementResolver;

/** Active leave types the employee may request on the date (I2: employment type of that date, gender). */
final readonly class ListAvailableLeaveTypes
{
    public function __construct(private EntitlementResolver $entitlements) {}

    /** @return list<LeaveType> */
    public function handle(Employee $employee, CarbonImmutable $at): array
    {
        return array_values(LeaveType::query()
            ->where('is_active', true)
            ->orderByDesc('is_system')
            ->orderBy('name_ar')
            ->get()
            ->filter(fn (LeaveType $type): bool => $this->entitlements->isEligible($employee, $type, $at))
            ->all());
    }
}
