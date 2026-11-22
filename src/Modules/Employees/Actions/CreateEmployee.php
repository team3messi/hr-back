<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Employees\Services\AssignmentRules;
use Modules\Identity\Actions\CreateEmployeeAccount;
use Modules\Identity\Models\User;
use Modules\Organization\Services\DepartmentRules;

/**
 * Creates the employee, the first job-history period (from the hire date) and the login account
 * with a generated temporary password, all in one transaction.
 */
final readonly class CreateEmployee
{
    public function __construct(
        private AssignmentRules $rules,
        private CreateEmployeeAccount $createAccount,
        private DepartmentRules $departments,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated StoreEmployeeRequest data
     * @return array{employee: Employee, user: User, temporary_password: string}
     */
    public function handle(array $data): array
    {
        return DB::transaction(function () use ($data): array {
            $employee = new Employee(['status' => EmployeeStatus::Active]);
            $employee->fill($data);

            $this->rules->assertActiveDepartment($employee->department_id);
            $this->rules->assertActiveJobTitle($employee->job_title_id);

            // Phase 10 (owner, like H-26: creating is like moving): nobody hires straight into a department they head
            // (or its subtree); another HR member, or the CEO / Deputy CEO, does it.
            $actor = Auth::user();
            if ($actor instanceof User) {
                try {
                    $this->departments->assertNoSelfReachOverEmployee($actor, $employee->department_id, null);
                } catch (AuthorizationException) {
                    throw new AuthorizationException(__('employees.self_manager_new_hire'));
                }
            }

            $employee->save();

            $actorId = Auth::id();
            EmployeeJobHistory::query()->create([
                'employee_id' => $employee->id,
                'department_id' => $employee->department_id,
                'job_title_id' => $employee->job_title_id,
                'employment_type' => $employee->employment_type,
                'started_on' => $employee->hire_date->toDateString(),
                'ended_on' => null,
                'changed_by_user_id' => is_string($actorId) ? $actorId : null,
            ]);

            $account = $this->createAccount->handle($employee);

            return ['employee' => $employee, ...$account];
        });
    }
}
