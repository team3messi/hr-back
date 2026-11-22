<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Financial-field hiding (Q26 / S5, decision e):
 * - an employee ALWAYS sees their own financial attributes;
 * - other viewers only with `employees.view_financial` (hr, administration);
 * - department managers therefore never see their staff's financial attributes (unless they also hold
 *   that permission through another role).
 */
final class FinancialAttributeFilter
{
    /** @param  string|null  $subjectEmployeeId  the employee whose data is shown */
    public function canView(?User $viewer, ?string $subjectEmployeeId = null): bool
    {
        if ($viewer === null) {
            return false;
        }

        if (OwnRecordGuard::isOwn($viewer, $subjectEmployeeId)) {
            return true;
        }

        return $viewer->can(Permission::EmployeesViewFinancial->value);
    }

    /**
     * Removes the financial attributes from $data unless the viewer may see them.
     *
     * @param  array<string, mixed>  $data
     * @param  string|null  $subjectEmployeeId  the employee whose data is shown
     * @param  list<string>  $financialAttributes  defaults to Employee::FINANCIAL_ATTRIBUTES
     * @return array<string, mixed>
     */
    public function filter(array $data, ?User $viewer, ?string $subjectEmployeeId = null, ?array $financialAttributes = null): array
    {
        if ($this->canView($viewer, $subjectEmployeeId)) {
            return $data;
        }

        return array_diff_key($data, array_flip($financialAttributes ?? Employee::FINANCIAL_ATTRIBUTES));
    }
}
