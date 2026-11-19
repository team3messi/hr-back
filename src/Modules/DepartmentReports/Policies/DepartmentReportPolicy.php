<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Policies;

use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * - view: department_reports.view_all (administration, hr), or a manager of the department or of an ancestor
 *   (a parent manager sees the sub-departments' reports, M7);
 * - work on it (refresh / notes / submit): the department's CURRENT manager only;
 * - cycles overview (completion, Late flags, the review report): performance.monitor.
 */
final class DepartmentReportPolicy
{
    public const string MONITOR = 'performance.monitor-cycles';

    public function view(User $user, DepartmentReport $report): bool
    {
        return $user->can(Permission::DepartmentReportsViewAll->value)
            || in_array($report->department_id, $user->employee?->managedDepartmentSubtreeIds() ?? [], true);
    }

    public function update(User $user, DepartmentReport $report): bool
    {
        $manager = Department::query()->whereKey($report->department_id)->value('manager_employee_id');

        return $user->employee_id !== null && $manager === $user->employee_id;
    }

    public function monitor(User $user): bool
    {
        return $user->can(Permission::PerformanceMonitor->value);
    }
}
