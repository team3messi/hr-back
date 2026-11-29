<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('returns the user, roles, permissions, employee summary and managed department subtree', function () {
    $root = Department::factory()->create();
    $child = Department::factory()->create(['parent_id' => $root->id]);
    Department::factory()->create(); // unrelated
    $jobTitle = JobTitle::factory()->create();
    $employee = Employee::factory()->create([
        'employee_number' => 'E00001', 'department_id' => $root->id, 'job_title_id' => $jobTitle->id,
    ]);
    $root->update(['manager_employee_id' => $employee->id]);
    $user = tap(User::factory()->forEmployee($employee)->create())->assignRole(['employee', 'hr']);

    Sanctum::actingAs($user);

    $response = $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.must_change_password', false)
        ->assertJsonPath('data.employee.id', $employee->id)
        ->assertJsonPath('data.employee.employee_number', 'E00001')
        ->assertJsonPath('data.employee.full_name_ar', $employee->full_name_ar)
        ->assertJsonPath('data.employee.department.id', $root->id)
        ->assertJsonPath('data.employee.job_title.id', $jobTitle->id)
        ->assertJsonPath('data.employee.has_photo', false)
        ->assertJsonMissingPath('data.password');

    expect($response->json('data.roles'))->toEqualCanonicalizing(['employee', 'hr'])
        ->and($response->json('data.permissions'))->toContain('accounts.manage')
        ->and($response->json('data.managed_department_ids'))->toEqualCanonicalizing([$root->id, $child->id]);
});

it('returns a null employee and no managed departments for accounts without an employee record', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.employee', null)
        ->assertJsonPath('data.managed_department_ids', [])
        ->assertJsonPath('data.permissions', ['audit.view', 'roles.manage', 'settings.manage'] /* G-05: devices stay with HR */);
});

it('works while the temporary password is still unchanged; V36: the deprecated flag is always false', function () {
    Sanctum::actingAs(User::factory()->mustChangePassword()->create());

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.must_change_password', false);
});

it('requires authentication', function () {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});
