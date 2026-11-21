<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Services\DepartmentRules;

final readonly class UpdateDepartment
{
    public function __construct(private DepartmentRules $rules) {}

    /**
     * Only the keys present in $data are changed. The actor never appoints themselves manager, directly or by
     * moving a department under one they manage (H-03).
     *
     * @param  array<string, mixed>  $data  validated UpdateDepartmentRequest data
     */
    public function handle(User $actor, Department $department, array $data): Department
    {
        return DB::transaction(function () use ($actor, $department, $data): Department {
            $department->fill($data);

            if ($department->isDirty('parent_id')) {
                // Serializes tree changes so concurrent moves (A under B, B under A) cannot create a cycle.
                $this->rules->lockTree();
                $this->rules->assertValidParent($department->parent_id, $department);
                $this->rules->assertNoSelfReach($actor, $department->parent_id, $department);
            }

            if ($department->isDirty('manager_employee_id')) {
                $this->rules->assertNotSelfAppointed($actor, $department->manager_employee_id);
                $this->rules->assertValidManager($department->manager_employee_id);
            }

            $department->save();

            return $department;
        });
    }
}
