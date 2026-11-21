<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Events\DepartmentReportSubmitted;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\DepartmentReports\Services\DepartmentCompletion;
use Modules\DepartmentReports\Services\DraftReports;
use Modules\DepartmentReports\Services\ReportCompiler;
use Modules\Identity\Models\User;

/**
 * The manager submits the report (M7): compiled one last time, then frozen. May complete the department's cycle
 * (M1: evaluations AND report). HR is notified (Phase 9).
 */
final readonly class SubmitDepartmentReport
{
    public function __construct(
        private DraftReports $drafts,
        private ReportCompiler $compiler,
        private DepartmentCompletion $completion,
    ) {}

    public function handle(DepartmentReport $report, User $user, ?string $notes): DepartmentReport
    {
        return DB::transaction(function () use ($report, $user, $notes): DepartmentReport {
            $locked = $this->drafts->lockDraft($report);
            $locked = $this->compiler->compileReport($locked->department, $this->drafts->cycleOf($locked));

            $locked->fill([
                'manager_notes' => $notes ?? $locked->manager_notes,
                'status' => DepartmentReport::SUBMITTED,
                'submitted_by_user_id' => $user->id,
                'submitted_at' => now(),
            ])->save();

            $departmentCycle = DepartmentCycle::query()->where('cycle_id', $locked->cycle_id)->where('department_id', $locked->department_id)->first();

            if ($departmentCycle instanceof DepartmentCycle) {
                $this->completion->recompute($departmentCycle);
            }

            DepartmentReportSubmitted::dispatch($locked->id);

            return $locked;
        });
    }
}
