<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\DepartmentReports\Services\DraftReports;
use Modules\DepartmentReports\Services\ReportCompiler;

/** The manager recompiles a draft report from current data (M7). */
final readonly class RefreshDepartmentReport
{
    public function __construct(
        private DraftReports $drafts,
        private ReportCompiler $compiler,
    ) {}

    public function handle(DepartmentReport $report): DepartmentReport
    {
        return DB::transaction(function () use ($report): DepartmentReport {
            $locked = $this->drafts->lockDraft($report);

            return $this->compiler->compileReport($locked->department, $this->drafts->cycleOf($locked));
        });
    }
}
