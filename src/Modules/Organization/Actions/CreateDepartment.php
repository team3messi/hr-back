<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Organization\Models\Department;
use Modules\Organization\Services\DepartmentRules;

final readonly class CreateDepartment
{
    public function __construct(private DepartmentRules $rules) {}

    /**
     * @param  array<string, mixed>  $data  validated StoreDepartmentRequest data
     */
    public function handle(array $data): Department
    {
        return DB::transaction(function () use ($data): Department {
            $department = new Department(['is_active' => true]);
            $department->fill($data);

            if ($department->parent_id !== null) {
                $this->rules->lockTree();
                $this->rules->assertValidParent($department->parent_id);
            }
            // Locks the manager's row so a concurrent termination cannot leave a terminated manager (P4).
            $this->rules->assertValidManager($department->manager_employee_id);

            $department->save();

            return $department;
        });
    }
}
