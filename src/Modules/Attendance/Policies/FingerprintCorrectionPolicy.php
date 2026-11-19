<?php

declare(strict_types=1);

namespace Modules\Attendance\Policies;

use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Fingerprint corrections (T7): an employee submits their own, or a manager on behalf of an employee in their
 * subtree (D4); HR records punches directly instead. Visibility: FingerprintCorrection::isVisibleTo().
 * Withdraw: the employee or the submitter, while pending. Decisions go through the approval steps.
 */
final class FingerprintCorrectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->employee_id !== null || $user->can(Permission::AttendanceViewAll->value);
    }

    public function view(User $user, FingerprintCorrection $correction): bool
    {
        return $correction->isVisibleTo($user);
    }

    public function createFor(User $user, Employee $employee): bool
    {
        if ($user->employee_id === null) {
            return false;
        }

        return $user->employee_id === $employee->id || ($user->employee?->isManagerOf($employee) ?? false);
    }

    public function withdraw(User $user, FingerprintCorrection $correction): bool
    {
        return $correction->status === CorrectionStatus::Pending
            && ($user->employee_id === $correction->employee_id || $user->id === $correction->submitted_by_user_id);
    }
}
