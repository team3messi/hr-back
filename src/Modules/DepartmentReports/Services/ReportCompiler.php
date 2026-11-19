<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Services;

use Modules\DepartmentReports\Contracts\ReportSection;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Organization\Models\Department;
use Modules\Performance\Models\PerformanceCycle;

/**
 * Compiles (or refreshes) a DRAFT department report from every registered section (tag 'department-report.sections').
 * A section that fails is recorded as unavailable instead of breaking the whole report.
 */
final readonly class ReportCompiler
{
    public const string TAG = 'department-report.sections';

    /** @return array<string, mixed> */
    public function compile(Department $department, PerformanceCycle $cycle): array
    {
        $sections = [];

        foreach (app()->tagged(self::TAG) as $section) {
            if ($section instanceof ReportSection) {
                $sections[$section->key()] = $section->compile($department, $cycle->year, $cycle->month, $cycle->id);
            }
        }

        // jsonb does not keep key order: `order` lists the sections in report order.
        return ['year' => $cycle->year, 'month' => $cycle->month, 'department_id' => $department->id, 'order' => array_keys($sections), 'sections' => $sections];
    }

    /** Creates the draft report on first call; recompiles a draft; never touches a submitted report. */
    public function compileReport(Department $department, PerformanceCycle $cycle): DepartmentReport
    {
        $report = DepartmentReport::query()->firstOrNew(['cycle_id' => $cycle->id, 'department_id' => $department->id], ['status' => DepartmentReport::DRAFT]);

        if ($report->exists && $report->isSubmitted()) {
            return $report;
        }

        $report->fill(['data' => $this->compile($department, $cycle), 'compiled_at' => now()])->save();

        return $report;
    }
}
