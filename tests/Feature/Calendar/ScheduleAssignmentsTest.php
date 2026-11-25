<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->schedule = WorkSchedule::factory()->withHours()->create();
});

describe('GET schedule-assignments', function () {
    it('lists assignments with their targets for hr and administration', function (Role $role) {
        $department = Department::factory()->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $this->schedule->id]);
        ScheduleAssignment::factory()->forDepartment($department)->create(['work_schedule_id' => $this->schedule->id]);
        actingAsUser(userWithRoleList($role));

        $this->getJson('/api/v1/schedule-assignments')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonStructure(['data' => [['id', 'work_schedule_id', 'work_schedule' => ['id', 'name'], 'scope', 'department_id', 'department', 'employee_id', 'employee', 'effective_from', 'effective_to']]]);
    })->with([[Role::Hr]]);

    it('filters by scope, department, employee and date', function () {
        $department = Department::factory()->create();
        $employee = Employee::factory()->create();
        ScheduleAssignment::factory()->create(['effective_from' => '2026-01-01', 'effective_to' => '2026-06-30']);
        $deptAssignment = ScheduleAssignment::factory()->forDepartment($department)->create();
        $empAssignment = ScheduleAssignment::factory()->forEmployee($employee)->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/schedule-assignments?scope=department')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $deptAssignment->id);
        $this->getJson("/api/v1/schedule-assignments?department_id={$department->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.department.id', $department->id);
        $this->getJson("/api/v1/schedule-assignments?employee_id={$employee->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $empAssignment->id)
            ->assertJsonPath('data.0.employee.employee_number', $employee->employee_number);
        $this->getJson('/api/v1/schedule-assignments?active_on=2026-11-19')->assertJsonCount(2, 'data');
    });

    it('validates filters', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/schedule-assignments?scope=team&active_on=19-11-2026')
            ->assertUnprocessable()->assertJsonValidationErrors(['scope', 'active_on']);
    });

    it('is forbidden without schedules.view_all', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->getJson('/api/v1/schedule-assignments')->assertForbidden();
    })->with(plainRoles());

    it('is forbidden for a department manager', function () {
        actingAsUser(managerUserOf(Department::factory()->create()));

        $this->getJson('/api/v1/schedule-assignments')->assertForbidden();
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/schedule-assignments')->assertUnauthorized();
    });
});

describe('POST schedule-assignments', function () {
    it('creates company, department and employee assignments', function () {
        $department = Department::factory()->create();
        $employee = Employee::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'company', 'effective_from' => '2026-01-01',
        ])->assertCreated()->assertJsonPath('data.scope', 'company')->assertJsonPath('data.effective_to', null);

        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'department', 'department_id' => $department->id,
            'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31',
        ])->assertCreated()->assertJsonPath('data.department_id', $department->id)->assertJsonPath('data.effective_to', '2026-12-31');

        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'employee', 'employee_id' => $employee->id, 'effective_from' => '2026-01-01',
        ])->assertCreated()->assertJsonPath('data.employee_id', $employee->id);

        expect(ScheduleAssignment::query()->count())->toBe(3);
    });

    it('requires scope and target to be consistent', function (array $payload, string $error) {
        actingAsUser(userWithRoleList(Role::Hr));
        $payload = array_map(fn ($value) => match ($value) {
            'DEPT' => Department::factory()->create()->id,
            'EMP' => Employee::factory()->create()->id,
            default => $value,
        }, $payload);

        $this->postJson('/api/v1/schedule-assignments', ['work_schedule_id' => $this->schedule->id, 'effective_from' => '2026-01-01', ...$payload])
            ->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'department scope without department' => [['scope' => 'department'], 'department_id'],
        'employee scope without employee' => [['scope' => 'employee'], 'employee_id'],
        'company scope with department' => [['scope' => 'company', 'department_id' => 'DEPT'], 'department_id'],
        'company scope with employee' => [['scope' => 'company', 'employee_id' => 'EMP'], 'employee_id'],
        'department scope with employee' => [['scope' => 'department', 'department_id' => 'DEPT', 'employee_id' => 'EMP'], 'employee_id'],
    ]);

    it('validates the payload', function (array $payload, string $error) {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedule-assignments', ['work_schedule_id' => $this->schedule->id, 'scope' => 'company', 'effective_from' => '2026-01-01', ...$payload])
            ->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing schedule' => [['work_schedule_id' => null], 'work_schedule_id'],
        'unknown schedule' => [['work_schedule_id' => '0195f3b0-0000-7000-8000-000000000000'], 'work_schedule_id'],
        'unknown scope' => [['scope' => 'team'], 'scope'],
        'missing start' => [['effective_from' => null], 'effective_from'],
        'bad date' => [['effective_from' => '01/01/2026'], 'effective_from'],
        'end before start' => [['effective_to' => '2025-12-31'], 'effective_to'],
    ]);

    it('rejects an inactive schedule', function () {
        $inactive = WorkSchedule::factory()->create(['is_active' => false]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedule-assignments', ['work_schedule_id' => $inactive->id, 'scope' => 'company', 'effective_from' => '2026-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('work_schedule_id');
    });

    it('rejects overlapping ranges for the same target', function (?string $existingTo, string $from, ?string $to) {
        $department = Department::factory()->create();
        ScheduleAssignment::factory()->forDepartment($department)->create(['effective_from' => '2026-03-01', 'effective_to' => $existingTo]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'department', 'department_id' => $department->id,
            'effective_from' => $from, 'effective_to' => $to,
        ])->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    })->with([
        'inside a closed range' => ['2026-06-30', '2026-04-01', '2026-04-30'],
        'touching the last day' => ['2026-06-30', '2026-06-30', null],
        'open-ended new before existing' => ['2026-06-30', '2026-01-01', null],
        'after an open-ended existing' => [null, '2027-01-01', '2027-02-01'],
        'covering the existing range' => ['2026-06-30', '2026-01-01', '2026-12-31'],
    ]);

    it('allows adjacent ranges and other targets', function () {
        $department = Department::factory()->create();
        ScheduleAssignment::factory()->forDepartment($department)->create(['effective_from' => '2026-03-01', 'effective_to' => '2026-06-30']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'department', 'department_id' => $department->id, 'effective_from' => '2026-07-01',
        ])->assertCreated();
        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'department', 'department_id' => Department::factory()->create()->id, 'effective_from' => '2026-04-01',
        ])->assertCreated();
        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'company', 'effective_from' => '2026-04-01',
        ])->assertCreated();
    });

    it('rejects two overlapping company assignments', function () {
        ScheduleAssignment::factory()->create(['effective_from' => '2020-01-01']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedule-assignments', ['work_schedule_id' => $this->schedule->id, 'scope' => 'company', 'effective_from' => '2026-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    });

    it('allows assigning a terminated employee', function () {
        $employee = Employee::factory()->terminated()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/schedule-assignments', [
            'work_schedule_id' => $this->schedule->id, 'scope' => 'employee', 'employee_id' => $employee->id, 'effective_from' => '2026-01-01',
        ])->assertCreated();
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->postJson('/api/v1/schedule-assignments', ['work_schedule_id' => $this->schedule->id, 'scope' => 'company', 'effective_from' => '2026-01-01'])
            ->assertForbidden();
    })->with([...plainRoles()]);

    it('requires authentication', function () {
        $this->postJson('/api/v1/schedule-assignments', [])->assertUnauthorized();
    });
});

describe('PATCH schedule-assignments/{id}', function () {
    it('updates dates without conflicting with itself', function () {
        $assignment = ScheduleAssignment::factory()->create(['effective_from' => '2026-01-01']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedule-assignments/{$assignment->id}", ['effective_to' => '2026-12-31'])
            ->assertOk()->assertJsonPath('data.effective_to', '2026-12-31');
    });

    it('changes the scope when the target is changed consistently', function () {
        $assignment = ScheduleAssignment::factory()->create();
        $employee = Employee::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedule-assignments/{$assignment->id}", ['scope' => 'department'])
            ->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->patchJson("/api/v1/schedule-assignments/{$assignment->id}", ['scope' => 'employee', 'employee_id' => $employee->id])
            ->assertOk()->assertJsonPath('data.scope', AssignmentScope::Employee->value);
    });

    it('rejects an update that creates an overlap', function () {
        $department = Department::factory()->create();
        ScheduleAssignment::factory()->forDepartment($department)->create(['effective_from' => '2026-07-01']);
        $first = ScheduleAssignment::factory()->forDepartment($department)->create(['effective_from' => '2026-01-01', 'effective_to' => '2026-06-30']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedule-assignments/{$first->id}", ['effective_to' => '2026-07-15'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    });

    it('keeps an existing inactive schedule but refuses switching to one', function () {
        $assignment = ScheduleAssignment::factory()->create(['effective_from' => '2026-01-01']);
        $assignment->schedule->update(['is_active' => false]);
        $inactive = WorkSchedule::factory()->create(['is_active' => false]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/schedule-assignments/{$assignment->id}", ['effective_to' => '2026-12-31'])->assertOk();
        $this->patchJson("/api/v1/schedule-assignments/{$assignment->id}", ['work_schedule_id' => $inactive->id])
            ->assertUnprocessable()->assertJsonValidationErrors('work_schedule_id');
    });

    it('is forbidden for a role without calendar rights (storekeeper)', function () {
        actingAsUser(userWithRoleList(Role::Storekeeper));

        $this->patchJson('/api/v1/schedule-assignments/'.ScheduleAssignment::factory()->create()->id, ['effective_to' => '2030-01-01'])->assertForbidden();
    });
});

describe('DELETE schedule-assignments/{id}', function () {
    it('deletes an assignment', function () {
        $assignment = ScheduleAssignment::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->deleteJson("/api/v1/schedule-assignments/{$assignment->id}")->assertNoContent();

        expect(ScheduleAssignment::query()->find($assignment->id))->toBeNull();
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->deleteJson('/api/v1/schedule-assignments/'.ScheduleAssignment::factory()->create()->id)->assertForbidden();
    })->with([...plainRoles()]);

    it('requires authentication', function () {
        $this->deleteJson('/api/v1/schedule-assignments/'.ScheduleAssignment::factory()->create()->id)->assertUnauthorized();
    });
});
