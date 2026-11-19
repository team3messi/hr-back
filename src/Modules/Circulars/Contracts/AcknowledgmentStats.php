<?php

declare(strict_types=1);

namespace Modules\Circulars\Contracts;

use Modules\Organization\Models\Department;

/**
 * Circular acknowledgment figures for the Phase 6 monthly department report ("circular acknowledgments").
 * Implemented by the Circulars module (worker 3), bound in its registrar; resolve with app(AcknowledgmentStats::class).
 */
interface AcknowledgmentStats
{
    /**
     * Circulars REQUIRING acknowledgment that were published in the calendar month (not withdrawn), counted over the
     * recipients who are employees of $department itself (not sub-departments; each department has its own report).
     */
    public function forDepartment(Department $department, int $year, int $month): DepartmentAcknowledgments;
}
