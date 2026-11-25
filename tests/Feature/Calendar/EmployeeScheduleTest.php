<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->parent = Department::factory()->create();
    $this->child = Department::factory()->childOf($this->parent)->create();
    $this->employee = Employee::factory()->inDepartment($this->child)->create();
    $this->companySchedule = WorkSchedule::factory()->withHours('08:00', '16:00')->create();
    $this->companyAssignment = ScheduleAssignment::factory()->create(['work_schedule_id' => $this->companySchedule->id]);
});

it('returns the resolved schedule, its source and the hours for a date', function () {
    actingAsUser(userWithRoleList(Role::Hr));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule?date=2026-11-16")
        ->assertOk()
        ->assertJsonPath('data.employee_id', $this->employee->id)
        ->assertJsonPath('data.date', '2026-11-16')
        ->assertJsonPath('data.is_working_day', true)
        ->assertJsonPath('data.source', 'company')
        ->assertJsonPath('data.assignment.id', $this->companyAssignment->id)
        ->assertJsonPath('data.override', null)
        ->assertJsonPath('data.schedule.id', $this->companySchedule->id)
        ->assertJsonPath('data.hours.starts_at', '2026-11-16T08:00:00+03:00')
        ->assertJsonPath('data.hours.ends_at', '2026-11-16T16:00:00+03:00')
        ->assertJsonPath('data.hours.duration_minutes', 480);
});

it('reports the department, employee and override sources', function () {
    actingAsUser(userWithRoleList(Role::Hr));
    $url = "/api/v1/employees/{$this->employee->id}/schedule?date=2026-11-16";

    ScheduleAssignment::factory()->forDepartment($this->parent)->create();
    $this->getJson($url)->assertJsonPath('data.source', 'department')->assertJsonPath('data.assignment.department_id', $this->parent->id);

    ScheduleAssignment::factory()->forEmployee($this->employee)->create();
    $this->getJson($url)->assertJsonPath('data.source', 'employee');

    $override = ScheduleOverride::factory()->create([
        'work_schedule_id' => WorkSchedule::factory()->withHours('09:00', '14:00')->create()->id,
        'starts_on' => '2026-11-15', 'ends_on' => '2026-11-17',
    ]);
    $this->getJson($url)
        ->assertJsonPath('data.source', 'override')
        ->assertJsonPath('data.override.id', $override->id)
        ->assertJsonPath('data.assignment', null)
        ->assertJsonPath('data.hours.starts_at', '2026-11-16T09:00:00+03:00');
});

it('has no hours on a weekend or holiday but still shows the schedule', function () {
    Holiday::factory()->create(['starts_on' => '2026-11-17', 'ends_on' => '2026-11-17']);
    actingAsUser(userWithRoleList(Role::Hr));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule?date=2026-11-20")
        ->assertJsonPath('data.is_weekend', true)->assertJsonPath('data.hours', null)->assertJsonPath('data.source', 'company');
    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule?date=2026-11-17")
        ->assertJsonPath('data.is_holiday', true)->assertJsonPath('data.is_working_day', false)->assertJsonPath('data.hours', null);
});

it('returns a night shift ending the next day', function () {
    ScheduleAssignment::factory()->forEmployee($this->employee)->create([
        'work_schedule_id' => WorkSchedule::factory()->withHours('22:00', '06:00', [4], crossesMidnight: true)->create()->id,
    ]);
    actingAsUser(userWithRoleList(Role::Hr));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule?date=2026-11-19")
        ->assertJsonPath('data.hours.starts_at', '2026-11-19T22:00:00+03:00')
        ->assertJsonPath('data.hours.ends_at', '2026-11-20T06:00:00+03:00')
        ->assertJsonPath('data.hours.crosses_midnight', true);
});

it('returns nulls when no rule covers the date', function () {
    $this->companyAssignment->delete();
    actingAsUser(userWithRoleList(Role::Hr));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule?date=2026-11-16")
        ->assertOk()->assertJsonPath('data.source', null)->assertJsonPath('data.schedule', null)->assertJsonPath('data.hours', null);
});

it('defaults to today', function () {
    $this->travelTo('2026-11-19 10:00:00');
    actingAsUser(userWithRoleList(Role::Hr));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule")->assertJsonPath('data.date', '2026-11-19');
});

it('validates the date', function () {
    actingAsUser(userWithRoleList(Role::Hr));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule?date=19/11/2026")->assertUnprocessable()->assertJsonValidationErrors('date');
});

it('lets the employee see their own schedule', function () {
    actingAsUser(User::factory()->forEmployee($this->employee)->create()->assignRole(Role::Employee->value));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule")->assertOk();
});

it('lets the department manager see schedules in the whole subtree', function () {
    actingAsUser(managerUserOf($this->parent));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule")->assertOk();
});

it('refuses the manager of another department', function () {
    actingAsUser(managerUserOf(Department::factory()->create()));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule")->assertNotFound(); // A.18: outside the viewer's scope
});

it('refuses a manager of a sub-department for the parent department staff', function () {
    $parentEmployee = Employee::factory()->inDepartment($this->parent)->create();
    actingAsUser(managerUserOf($this->child));

    $this->getJson("/api/v1/employees/{$parentEmployee->id}/schedule")->assertNotFound(); // A.18
});

it('allows hr and administration (schedules.view_all)', function (Role $role) {
    actingAsUser(userWithRoleList($role));

    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule")->assertOk();
})->with([[Role::Hr]]);

it('refuses other roles', function (Role $role) {
    actingAsUser(userWithRoleList($role));

    // A.18: a role that may see the employee (the CEO / Deputy) gets 403; one that may not see them gets 404.
    $sees = in_array($role, [Role::Ceo, Role::DeputyCeo], true);
    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule")->assertStatus($sees ? 403 : 404);
})->with(plainRoles());

it('returns 404 for an unknown employee', function () {
    actingAsUser(userWithRoleList(Role::Hr));

    $this->getJson('/api/v1/employees/0195f3b0-0000-7000-8000-000000000000/schedule')->assertNotFound();
});

it('requires authentication', function () {
    $this->getJson("/api/v1/employees/{$this->employee->id}/schedule")->assertUnauthorized();
});
