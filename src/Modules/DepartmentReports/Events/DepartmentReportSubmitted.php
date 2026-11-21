<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** M7 (Phase 9): a department manager submitted the monthly report: HR is told. */
final readonly class DepartmentReportSubmitted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $reportId) {}
}
