<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Contracts;

use Modules\Organization\Models\Department;

/**
 * One part of the monthly department report (M7), compiled from one data source for the department's DIRECT staff.
 * Implementations are registered with the 'department-report.sections' container tag (order = report order).
 */
interface ReportSection
{
    /** Stable key in the report data, e.g. "attendance". */
    public function key(): string;

    /**
     * @param  string  $cycleId  the performance cycle (for sections that need it, e.g. evaluations)
     * @return array<string, mixed> JSON-serializable section data
     */
    public function compile(Department $department, int $year, int $month, string $cycleId): array;
}
