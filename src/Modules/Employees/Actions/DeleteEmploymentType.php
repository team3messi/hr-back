<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Employees\Services\EmploymentTypeUsage;
use Modules\Leave\Models\LeaveEntitlementDefault;

/**
 * V52: removes a type from the list. A type an employee, a contract or a job-history period carries is never deleted:
 * it is cancelled (deactivated), so old records stay readable and it is no longer offered. An unused type is deleted
 * with its leave entitlement rows. The last active type stays.
 */
final readonly class DeleteEmploymentType
{
    public function __construct(private SaveEmploymentType $save, private EmploymentTypeUsage $usage) {}

    /** @return bool true when deleted, false when only cancelled */
    public function handle(EmploymentTypeRecord $type): bool
    {
        return DB::transaction(function () use ($type): bool {
            if ($type->is_active && $this->save->isLastActive($type)) {
                throw ValidationException::withMessages(['type' => __('employees.employment_type_last_active')]);
            }

            if ($this->usage->isUsed($type->code)) {
                $type->update(['is_active' => false]);

                return false;
            }

            LeaveEntitlementDefault::query()->where('employment_type', $type->code)->delete();
            $type->delete();

            return true;
        });
    }
}
