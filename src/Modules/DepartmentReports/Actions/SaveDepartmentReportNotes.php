<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\DepartmentReports\Services\DraftReports;

/** The manager's notes on a draft report (M7). */
final readonly class SaveDepartmentReportNotes
{
    public function __construct(private DraftReports $drafts) {}

    public function handle(DepartmentReport $report, ?string $notes): DepartmentReport
    {
        return DB::transaction(function () use ($report, $notes): DepartmentReport {
            $locked = $this->drafts->lockDraft($report);
            $locked->fill(['manager_notes' => $notes])->save();

            return $locked;
        });
    }
}
