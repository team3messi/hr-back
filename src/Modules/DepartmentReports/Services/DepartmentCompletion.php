<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Services;

use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Performance\Contracts\EvaluationProgress;

/**
 * M1 completion rule: a department's cycle is complete only when BOTH its manager's evaluations (the forms they
 * evaluate, excluded ones count as done) and its report are submitted. completed_at follows reopenings (cleared
 * when a form is reopened); the Late flag is never cleared.
 */
final readonly class DepartmentCompletion
{
    public function __construct(private EvaluationProgress $progress) {}

    public function recompute(DepartmentCycle $departmentCycle): DepartmentCycle
    {
        $locked = DepartmentCycle::query()->lockForUpdate()->findOrFail($departmentCycle->id);

        $total = 0;
        $done = 0;

        if ($locked->manager_employee_id !== null) {
            $snapshot = $this->progress->forEvaluator($locked->cycle_id, $locked->manager_employee_id);
            $total = $snapshot->total;
            $done = $snapshot->done();
        }

        $report = DepartmentReport::query()->where('cycle_id', $locked->cycle_id)->where('department_id', $locked->department_id)->first();
        $reportSubmittedAt = $report instanceof DepartmentReport && $report->isSubmitted() ? $report->submitted_at : null;
        $complete = $done >= $total && $reportSubmittedAt !== null;

        $locked->fill([
            'evaluations_total' => $total,
            'evaluations_submitted' => $done,
            'report_submitted_at' => $reportSubmittedAt,
            'completed_at' => $complete ? ($locked->completed_at ?? now()) : null,
        ])->save();

        return $locked;
    }
}
