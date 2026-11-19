<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Organization\Models\Department;
use Modules\Organization\Services\DepartmentRules;

/**
 * A department can only be (re)activated if its parent is active.
 */
final readonly class ActivateDepartment
{
    public function __construct(private DepartmentRules $rules) {}

    public function handle(Department $department): Department
    {
        return DB::transaction(function () use ($department): Department {
            // Serialized with a concurrent deactivation of the parent.
            $this->rules->lockTree();
            $department->refresh();

            if ($department->is_active) {
                return $department;
            }

            if ($department->parent !== null && ! $department->parent->is_active) {
                throw ValidationException::withMessages(['department' => __('organization.parent_inactive')]);
            }

            $department->update(['is_active' => true]);

            return $department;
        });
    }
}
