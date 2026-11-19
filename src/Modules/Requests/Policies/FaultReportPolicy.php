<?php

declare(strict_types=1);

namespace Modules\Requests\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Requests\Models\FaultReport;

/**
 * Fault reports (D10, E11): any user linked to an employee may report; the reporter, the current manager(s)
 * of the recorded department (subtree) and fault_reports.manage (Administration) may see a report; only
 * fault_reports.manage changes its status. HR (requests.view_all) does not see fault reports.
 */
final class FaultReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->employee_id !== null || $user->can(Permission::FaultReportsManage->value);
    }

    public function view(User $user, FaultReport $report): bool
    {
        return $report->isVisibleTo($user);
    }

    public function create(User $user): bool
    {
        return $user->employee_id !== null;
    }

    public function changeStatus(User $user, FaultReport $report): bool
    {
        return $user->can(Permission::FaultReportsManage->value);
    }
}
