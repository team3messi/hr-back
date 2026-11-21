<?php

declare(strict_types=1);

namespace Tests\Feature\Workflow\Support;

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * Workflow test fixture:
 *
 *   GM (top, manager: $topManager)
 *   └── IT (manager: $manager)
 *        └── $employee
 *   HRD (top, no manager): $hr, $admin (both hr role since Phase 9)
 *   EXEC (top, no manager): $ceo (V20b: every role but system_admin needs an employee-linked account)
 *
 * Seeds roles and the default chains (administrative_need: manager → administration, leave: manager → hr).
 */
final class World
{
    public Department $gm;

    public Department $it;

    public Department $hrd;

    public Employee $topManager;

    public Employee $manager;

    public Employee $employee;

    public User $hr;

    public User $admin;

    public User $ceo;

    public static function build(): self
    {
        Artisan::call('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => LeaveSetupSeeder::class, '--force' => true]);
        TestRequest::$hooks = [];
        TestRequest::$type = RequestType::AdministrativeNeed;

        $world = new self;
        $world->gm = Department::factory()->create(['code' => 'GM']);
        $world->it = Department::factory()->childOf($world->gm)->create(['code' => 'IT']);
        $world->hrd = Department::factory()->create(['code' => 'HRD']);

        $world->topManager = self::employee($world->gm);
        $world->manager = self::employee($world->it);
        $world->employee = self::employee($world->it);
        $world->gm->update(['manager_employee_id' => $world->topManager->id]);
        $world->it->update(['manager_employee_id' => $world->manager->id]);

        $world->hr = self::user(self::employee($world->hrd, ['hr']));
        $world->admin = self::user(self::employee($world->hrd, ['hr']));
        $world->admin->update(['name' => 'Admin']);
        $world->ceo = self::user(self::employee(Department::factory()->create(['code' => 'EXEC']), ['ceo']));
        $world->ceo->update(['name' => 'CEO']);

        return $world;
    }

    /** An active employee with an active account (roles: employee + $roles). */
    public static function employee(Department $department, array $roles = []): Employee
    {
        $employee = Employee::factory()->inDepartment($department)->create();
        User::factory()->forEmployee($employee)->create()->assignRole(['employee', ...$roles]);

        return $employee->refresh();
    }

    public static function user(Employee $employee): User
    {
        return $employee->user ?? throw new \LogicException('Employee without an account.');
    }

    public static function engine(): ApprovalEngine
    {
        return app(ApprovalEngine::class);
    }

    /** Submits a test request of $requester (by $submitter, default the requester's own account). */
    public static function submit(Employee $requester, ?User $submitter = null): ApprovalInstance
    {
        return self::engine()->submit(TestRequest::for($requester), $submitter ?? self::user($requester));
    }
}
