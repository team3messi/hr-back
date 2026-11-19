<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Performance\Models\AnnualEvaluationSummary;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An employee's year-end summary (M6), with the same visibility as their evaluations: the employee, their current
 * manager(s), Admin/HR (evaluations.view_all). Others → 404. No summary yet → null.
 */
final class ShowEmployeeYearSummary
{
    public function handle(Employee $employee, int $year, User $user): ?AnnualEvaluationSummary
    {
        if (! self::allows($user, $employee)) {
            throw new NotFoundHttpException;
        }

        return AnnualEvaluationSummary::query()->where('employee_id', $employee->id)->where('year', $year)->first();
    }

    public static function allows(User $user, Employee $employee): bool
    {
        return $user->is_active && (
            $user->employee_id === $employee->id
            || $user->can(Permission::EvaluationsViewAll->value)
            || ($user->employee?->isManagerOf($employee) ?? false)
        );
    }
}
