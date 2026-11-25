<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once __DIR__.'/../Employees/Support/helpers.php';

/*
 * H-03 / G-07: nobody appoints themselves a department manager, directly or by moving a department under one they
 * manage. Another holder of organization.manage can.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->it = Department::factory()->create();
    $this->hr = userWithRoles([Role::Hr]);
});

it('refuses (403) to make the caller the manager of an existing department, and changes nothing', function () {
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/departments/{$this->it->id}", ['manager_employee_id' => $this->hr->employee_id])
        ->assertForbidden();

    expect($this->it->fresh()?->manager_employee_id)->toBeNull();
});

it('refuses (403) to create a department managed by the caller', function () {
    Sanctum::actingAs($this->hr);

    $this->postJson('/api/v1/departments', ['code' => 'NEW', 'name_ar' => 'جديد', 'manager_employee_id' => $this->hr->employee_id])
        ->assertForbidden();

    expect(Department::query()->where('code', 'NEW')->exists())->toBeFalse();
});

it('lets another HR member appoint them, and lets them appoint someone else or keep themselves while editing', function () {
    $other = Employee::factory()->create();

    Sanctum::actingAs(userWithRoles([Role::Hr]));
    $this->patchJson("/api/v1/departments/{$this->it->id}", ['manager_employee_id' => $this->hr->employee_id])->assertOk();

    Sanctum::actingAs($this->hr);
    $this->patchJson("/api/v1/departments/{$this->it->id}", ['name_ar' => 'تقنية', 'manager_employee_id' => $this->hr->employee_id])
        ->assertOk(); // unchanged manager: no new appointment
    $this->patchJson("/api/v1/departments/{$this->it->id}", ['manager_employee_id' => $other->id])->assertOk();

    expect($this->it->fresh()?->manager_employee_id)->toBe($other->id);
});

it('refuses (403) to move a department under one the caller manages, at any depth', function () {
    $sub = Department::factory()->childOf($this->it)->create();
    makeDepartmentManager($this->hr->employee()->firstOrFail(), $this->it);
    $sales = Department::factory()->create();
    Sanctum::actingAs($this->hr);

    foreach ([$this->it, $sub] as $target) {
        $this->patchJson("/api/v1/departments/{$sales->id}", ['parent_id' => $target->id])->assertForbidden();
    }

    expect($sales->fresh()?->parent_id)->toBeNull();

    Sanctum::actingAs(userWithRoles([Role::Hr]));
    $this->patchJson("/api/v1/departments/{$sales->id}", ['parent_id' => $sub->id])->assertOk();
});

it('allows a move inside a subtree the caller already manages, and a move out of it', function () {
    $a = Department::factory()->childOf($this->it)->create();
    $b = Department::factory()->childOf($this->it)->create();
    makeDepartmentManager($this->hr->employee()->firstOrFail(), $this->it);
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/departments/{$b->id}", ['parent_id' => $a->id])->assertOk();
    $this->patchJson("/api/v1/departments/{$b->id}", ['parent_id' => null])->assertOk();
});

it('still refuses callers without organization.manage before anything else', function () {
    $employee = userWithRoles();
    Sanctum::actingAs($employee);

    $this->patchJson("/api/v1/departments/{$this->it->id}", ['manager_employee_id' => $employee->employee_id])->assertForbidden();
});

it('compares ids case-insensitively: an upper-case own id or a cycle through an upper-case parent is refused', function () {
    $child = Department::factory()->childOf($this->it)->create();
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/departments/{$this->it->id}", ['manager_employee_id' => strtoupper((string) $this->hr->employee_id)])->assertForbidden();
    $this->patchJson("/api/v1/departments/{$this->it->id}", ['parent_id' => strtoupper($child->id)])
        ->assertUnprocessable()->assertJsonValidationErrors('parent_id');

    expect($this->it->fresh()?->manager_employee_id)->toBeNull()->and($this->it->fresh()?->parent_id)->toBeNull();
});

describe('H-26: moving an employee into a department the caller heads', function () {
    beforeEach(function () {
        makeDepartmentManager($this->hr->employee()->firstOrFail(), $this->it);
        $this->sub = Department::factory()->childOf($this->it)->create();
        $this->other = Department::factory()->create();
        $this->victim = Employee::factory()->inDepartment($this->other)->create();
    });

    it('is refused (403) into the department or its subtree, and nothing changes', function () {
        Sanctum::actingAs($this->hr);

        foreach ([$this->it, $this->sub] as $target) {
            $this->patchJson("/api/v1/employees/{$this->victim->id}", ['department_id' => $target->id])->assertForbidden();
        }

        expect($this->victim->fresh()?->department_id)->toBe($this->other->id);
    });

    it('is allowed to another HR member, within the caller\'s own reach, and out of it', function () {
        $inside = Employee::factory()->inDepartment($this->it)->create();
        Sanctum::actingAs($this->hr);
        $this->patchJson("/api/v1/employees/{$inside->id}", ['department_id' => $this->sub->id])->assertOk();
        $this->patchJson("/api/v1/employees/{$inside->id}", ['department_id' => $this->other->id])->assertOk();

        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $this->patchJson("/api/v1/employees/{$this->victim->id}", ['department_id' => $this->it->id])->assertOk();
    });
});
