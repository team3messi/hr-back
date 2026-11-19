<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Sections;

use Modules\Circulars\Contracts\AcknowledgmentStats;
use Modules\DepartmentReports\Contracts\ReportSection;
use Modules\Organization\Models\Department;

/**
 * Circular acknowledgments of the month (Phase 7 hook): read from Circulars' AcknowledgmentStats once that module
 * binds it; until then the section says it is not available.
 */
final class CircularsSection implements ReportSection
{
    public function key(): string
    {
        return 'circulars';
    }

    public function compile(Department $department, int $year, int $month, string $cycleId): array
    {
        if (! app()->bound(AcknowledgmentStats::class)) {
            return ['available' => false];
        }

        $stats = app(AcknowledgmentStats::class)->forDepartment($department, $year, $month);

        return [
            'available' => true,
            'circulars' => $stats->circulars,
            'sent' => $stats->sent,
            'acknowledged' => $stats->acknowledged,
            'pending' => $stats->pending,
        ];
    }
}
