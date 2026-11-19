<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Services;

use Illuminate\Validation\ValidationException;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Performance\Models\PerformanceCycle;

/** Locks a report for the manager's work on it; a submitted report never changes (M7). */
final class DraftReports
{
    public function lockDraft(DepartmentReport $report): DepartmentReport
    {
        $locked = DepartmentReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();

        if ($locked->isSubmitted()) {
            throw ValidationException::withMessages(['report' => __('department_reports.already_submitted')]);
        }

        return $locked;
    }

    public function cycleOf(DepartmentReport $report): PerformanceCycle
    {
        return PerformanceCycle::query()->whereKey($report->cycle_id)->firstOrFail();
    }
}
