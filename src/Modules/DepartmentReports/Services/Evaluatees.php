<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Services;

use Carbon\CarbonImmutable;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Performance\Services\EvaluatorResolver;

/**
 * Before the cycle opens (month-end alert): how many forms each manager will evaluate (M2), with the SAME rules
 * Performance uses when it opens the forms: active employees hired by the 15th of the month, each evaluated by the
 * first active manager up their department chain (so a sub-department's manager counts for the parent's manager, and
 * the staff of a manager-less sub-department for the next manager up).
 */
final readonly class Evaluatees
{
    public function __construct(private EvaluatorResolver $evaluators) {}

    /** @return array<string, int> evaluator employee id => forms */
    public function countsFor(CarbonImmutable $month): array
    {
        $hiredBy = $month->startOfMonth()->day(15)->toDateString();
        $counts = [];

        $employees = Employee::query()
            ->with(['department.manager', 'department.parent'])
            ->where('status', EmployeeStatus::Active)
            ->whereDate('hire_date', '<=', $hiredBy)
            ->get();

        foreach ($employees as $employee) {
            $evaluator = $this->evaluators->evaluatorFor($employee);

            if ($evaluator !== null) {
                $counts[$evaluator->id] = ($counts[$evaluator->id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    public function isActive(string $employeeId): bool
    {
        return Employee::query()->whereKey($employeeId)->where('status', EmployeeStatus::Active)->exists();
    }
}
