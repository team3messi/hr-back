<?php

declare(strict_types=1);

namespace Modules\Circulars\Services;

use Carbon\CarbonImmutable;
use Modules\Circulars\Contracts\AcknowledgmentStats;
use Modules\Circulars\Contracts\DepartmentAcknowledgments;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/** AcknowledgmentStats from circular_recipients (department as of publication; terminated non-acknowledgers left out). */
final class CircularAcknowledgmentStats implements AcknowledgmentStats
{
    public function forDepartment(Department $department, int $year, int $month): DepartmentAcknowledgments
    {
        $start = CarbonImmutable::create($year, $month, 1)?->startOfDay() ?? CarbonImmutable::now()->startOfMonth();

        $rows = CircularRecipient::query()
            ->where('department_id', $department->id)
            ->whereHas('circular', fn ($c) => $c->where('requires_acknowledgment', true)
                ->whereNull('withdrawn_at')
                ->where('published_at', '>=', $start)
                ->where('published_at', '<', $start->addMonth()))
            // A recipient terminated without acknowledging is no longer counted (neither sent nor pending).
            ->where(fn ($q) => $q->whereNotNull('acknowledged_at')
                ->orWhereIn('employee_id', Employee::query()->select('id')->where('status', EmployeeStatus::Active)))
            ->get(['circular_id', 'acknowledged_at']);

        $acknowledged = $rows->whereNotNull('acknowledged_at')->count();

        return new DepartmentAcknowledgments(
            departmentId: $department->id,
            year: $year,
            month: $month,
            circulars: $rows->pluck('circular_id')->unique()->count(),
            sent: $rows->count(),
            acknowledged: $acknowledged,
            pending: $rows->count() - $acknowledged,
        );
    }
}
