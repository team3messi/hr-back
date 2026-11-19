<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Illuminate\Validation\ValidationException;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

/**
 * Employees can only be placed in active departments and given active job titles (Q1).
 */
final class AssignmentRules
{
    public function assertActiveDepartment(string $departmentId): void
    {
        if (! Department::query()->whereKey($departmentId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['department_id' => __('employees.department_inactive')]);
        }
    }

    public function assertActiveJobTitle(string $jobTitleId): void
    {
        if (! JobTitle::query()->whereKey($jobTitleId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['job_title_id' => __('employees.job_title_inactive')]);
        }
    }
}
