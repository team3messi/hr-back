<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Sections;

use Modules\DepartmentReports\Contracts\ReportSection;
use Modules\Organization\Models\Department;
use Modules\Performance\Contracts\EvaluationProgress;

/** Evaluations of the department's staff for this cycle: x / y done (Performance's EvaluationProgress). */
final readonly class EvaluationsSection implements ReportSection
{
    public function __construct(private EvaluationProgress $progress) {}

    public function key(): string
    {
        return 'evaluations';
    }

    public function compile(Department $department, int $year, int $month, string $cycleId): array
    {
        $snapshot = $this->progress->forDepartment($cycleId, $department->id);

        return [
            'total' => $snapshot->total,
            'submitted' => $snapshot->submitted,
            'excluded' => $snapshot->excluded,
            'remaining' => $snapshot->remaining(),
        ];
    }
}
