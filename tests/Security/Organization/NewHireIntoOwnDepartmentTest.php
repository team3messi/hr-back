<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision "Fixed instead", §8.3 #7 residual). A new hire created straight into one's own
 * department follows the H-26 rule (creating is like moving): an HR member who heads (or is in the reach of) that
 * department can't do it alone; another HR member, or the CEO / Deputy, does it.
 * Scenario: HR member A heads department D and creates an employee directly in D → gains a subordinate without a second
 * person. Safe: 403 or 422 for A; 201 for another HR member.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

require_once dirname(__DIR__, 2).'/Feature/Employees/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->headHr = userWithRoles([Role::Hr]);
    $this->own = Department::factory()->create(['manager_employee_id' => $this->headHr->employee_id]);
    $this->child = Department::factory()->childOf($this->own)->create();
    $this->otherHr = userWithRoles([Role::Hr]);
});

function newHirePayload(string $departmentId, string $number): array
{
    return ['employee_number' => $number, 'full_name_ar' => 'موظف جديد', 'email' => strtolower($number).'@company.test', 'gender' => 'female',
        'department_id' => $departmentId, 'job_title_id' => JobTitle::factory()->create()->id, 'hire_date' => '2026-11-22', 'employment_type' => 'permanent'];
}

it('Own-department hire: an HR member who heads a department cannot create a hire straight into it (or its subtree)', function () {
    Sanctum::actingAs($this->headHr);
    foreach ([[$this->own->id, 'E-7001'], [$this->child->id, 'E-7002']] as [$department, $number]) {
        expect($this->postJson('/api/v1/employees', newHirePayload($department, $number))->status())->toBeIn([403, 422]);
    }
});

it('Own-department hire guard: another HR member creates the hire', function () {
    Sanctum::actingAs($this->otherHr);
    $this->postJson('/api/v1/employees', newHirePayload($this->own->id, 'E-7003'))->assertCreated();
});
