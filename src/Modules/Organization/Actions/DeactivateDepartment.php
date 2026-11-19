<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Organization\Models\Department;
use Modules\Organization\Services\DepartmentRules;

/**
 * P5: a department cannot be deactivated while it still has active employees or active
 * sub-departments; the error lists what must be moved first.
 */
final readonly class DeactivateDepartment
{
    public function __construct(private DepartmentRules $rules) {}

    public function handle(Department $department): Department
    {
        return DB::transaction(function () use ($department): Department {
            // Serialized with moves / creations under this department.
            $this->rules->lockTree();
            $department->refresh();

            return $this->deactivate($department);
        });
    }

    private function deactivate(Department $department): Department
    {
        if (! $department->is_active) {
            return $department;
        }

        $messages = [];

        $activeEmployees = $department->employees()->where('status', EmployeeStatus::Active)->count();
        if ($activeEmployees > 0) {
            $messages[] = __('organization.has_active_employees', ['count' => $activeEmployees]);
        }

        $activeChildren = $department->children()->where('is_active', true)->orderBy('code')->get();
        if ($activeChildren->isNotEmpty()) {
            $messages[] = __('organization.has_active_children', [
                'departments' => $activeChildren->map(fn (Department $child): string => "{$child->name} ({$child->code})")->implode(', '),
            ]);
        }

        if ($messages !== []) {
            throw ValidationException::withMessages(['department' => $messages]);
        }

        $department->update(['is_active' => false]);

        return $department;
    }
}
