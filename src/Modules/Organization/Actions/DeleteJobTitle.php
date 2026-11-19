<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Organization\Models\JobTitle;

/**
 * A job title can only be deleted while nobody uses it (current or past employees, job history).
 * A used title must be deactivated instead.
 */
final class DeleteJobTitle
{
    public function handle(JobTitle $jobTitle): void
    {
        $used = $jobTitle->employees()->withTrashed()->exists()
            || EmployeeJobHistory::query()->where('job_title_id', $jobTitle->id)->exists();

        if ($used) {
            throw ValidationException::withMessages(['job_title' => __('organization.job_title_in_use')]);
        }

        $jobTitle->delete();
    }
}
