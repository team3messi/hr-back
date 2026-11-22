<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\ScheduleOverrideTarget;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once __DIR__.'/w3_helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->schedule = WorkSchedule::factory()->withHours('09:00', '14:00')->create();
});

function w3OverridePayload(WorkSchedule $schedule, array $overrides = []): array
{
    return array_merge([
        'work_schedule_id' => $schedule->id,
        'name_ar' => 'دوام رمضان',
        'name_en' => 'Ramadan hours',
        'starts_on' => '2027-02-08',
        'ends_on' => '2027-03-09',
        'applies_to_everyone' => true,
    ], $overrides);
}

describe('GET schedule-overrides', function () {
    it('lists overrides with targets for hr and administration', function (Role $role) {
        $override = ScheduleOverride::factory()->create(['applies_to_everyone' => false, 'work_schedule_id' => $this->schedule->id]);
        $department = Department::factory()->create();
        ScheduleOverrideTarget::query()->create(['schedule_override_id' => $override->id, 'department_id' => $department->id]);
        ScheduleOverride::factory()->create();
        w3ActingAs(w3User($role));

        $this->getJson('/api/v1/schedule-overrides')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonStructure(['data' => [['id', 'name', 'name_ar', 'name_en', 'work_schedule_id', 'work_schedule', 'starts_on', 'ends_on', 'applies_to_everyone', 'departments', 'employees']]]);
    })->with([[Role::Hr]]);

    it('filters by active_on', function () {
        ScheduleOverride::factory()->create(['starts_on' => '2026-01-01', 'ends_on' => '2026-01-31']);
        $current = ScheduleOverride::factory()->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30']);
        w3ActingAs(w3User(Role::Hr));

        $this->getJson('/api/v1/schedule-overrides?active_on=2026-11-19')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $current->id);
    });

    it('is forbidden without schedules.view_all', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->getJson('/api/v1/schedule-overrides')->assertForbidden();
    })->with(['employee' => [Role::Employee], 'system_admin' => [Role::SystemAdmin]]);

    it('shows the CEO only the overrides waiting for their approval (owner, 2026-11-22)', function () {
        ScheduleOverride::factory()->create(); // applied: not in the CEO's queue
        w3ActingAs(w3User(Role::Ceo));

        $this->getJson('/api/v1/schedule-overrides')->assertOk()->assertJsonCount(0, 'data');
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/schedule-overrides')->assertUnauthorized();
    });
});

describe('POST schedule-overrides', function () {
    it('creates an override for everyone', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedule-overrides', w3OverridePayload($this->schedule))
            ->assertCreated()
            ->assertJsonPath('data.applies_to_everyone', true)
            ->assertJsonPath('data.starts_on', '2027-02-08')
            ->assertJsonPath('data.departments', [])
            ->assertJsonPath('data.employees', []);
    });

    it('creates an override for chosen departments and employees', function () {
        $department = Department::factory()->create();
        $employee = Employee::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $id = $this->postJson('/api/v1/schedule-overrides', w3OverridePayload($this->schedule, [
            'applies_to_everyone' => false,
            'department_ids' => [$department->id],
            'employee_ids' => [$employee->id],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.departments.0.id', $department->id)
            ->assertJsonPath('data.employees.0.id', $employee->id)
            ->json('data.id');

        expect(ScheduleOverrideTarget::query()->where('schedule_override_id', $id)->count())->toBe(2);
    });

    it('validates the payload', function (array $payload, string $error) {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedule-overrides', w3OverridePayload($this->schedule, $payload))
            ->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing name' => [['name_ar' => null], 'name_ar'],
        'missing schedule' => [['work_schedule_id' => null], 'work_schedule_id'],
        'missing everyone flag' => [['applies_to_everyone' => null], 'applies_to_everyone'],
        'ends before starts' => [['ends_on' => '2027-02-07'], 'ends_on'],
        'no targets and not everyone' => [['applies_to_everyone' => false], 'department_ids'],
        'unknown department' => [['applies_to_everyone' => false, 'department_ids' => ['0195f3b0-0000-7000-8000-000000000000']], 'department_ids.0'],
    ]);

    it('rejects targets on an override for everyone', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedule-overrides', w3OverridePayload($this->schedule, ['employee_ids' => [Employee::factory()->create()->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('applies_to_everyone');
    });

    it('rejects an inactive schedule', function () {
        $inactive = WorkSchedule::factory()->create(['is_active' => false]);
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/schedule-overrides', w3OverridePayload($inactive))
            ->assertUnprocessable()->assertJsonValidationErrors('work_schedule_id');
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->postJson('/api/v1/schedule-overrides', w3OverridePayload($this->schedule))->assertForbidden();
    })->with([...w3PlainRoles()]);

    it('requires authentication', function () {
        $this->postJson('/api/v1/schedule-overrides', [])->assertUnauthorized();
    });
});

describe('PATCH schedule-overrides/{id}', function () {
    it('replaces only the target list that is sent', function () {
        $override = ScheduleOverride::factory()->create(['applies_to_everyone' => false]);
        $keptEmployee = Employee::factory()->create();
        ScheduleOverrideTarget::query()->create(['schedule_override_id' => $override->id, 'employee_id' => $keptEmployee->id]);
        ScheduleOverrideTarget::query()->create(['schedule_override_id' => $override->id, 'department_id' => Department::factory()->create()->id]);
        $newDepartment = Department::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['department_ids' => [$newDepartment->id]])
            ->assertOk()
            ->assertJsonCount(1, 'data.departments')
            ->assertJsonPath('data.departments.0.id', $newDepartment->id)
            ->assertJsonPath('data.employees.0.id', $keptEmployee->id);
    });

    it('clears targets when switched to everyone', function () {
        $override = ScheduleOverride::factory()->create(['applies_to_everyone' => false]);
        ScheduleOverrideTarget::query()->create(['schedule_override_id' => $override->id, 'department_id' => Department::factory()->create()->id]);
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['applies_to_everyone' => true])
            ->assertOk()->assertJsonPath('data.departments', []);

        expect(ScheduleOverrideTarget::query()->count())->toBe(0);
    });

    it('requires targets when switched away from everyone', function () {
        $override = ScheduleOverride::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['applies_to_everyone' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('department_ids');
    });

    it('validates the resulting dates', function () {
        $override = ScheduleOverride::factory()->create(['starts_on' => '2027-02-08', 'ends_on' => '2027-03-09']);
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['starts_on' => '2027-03-10'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    });

    it('is forbidden for a role without calendar rights (storekeeper)', function () {
        w3ActingAs(w3User(Role::Storekeeper));

        $this->patchJson('/api/v1/schedule-overrides/'.ScheduleOverride::factory()->create()->id, ['name_en' => 'x'])->assertForbidden();
    });
});

describe('DELETE schedule-overrides/{id}', function () {
    it('deletes an override and its targets', function () {
        $override = ScheduleOverride::factory()->create(['applies_to_everyone' => false]);
        ScheduleOverrideTarget::query()->create(['schedule_override_id' => $override->id, 'employee_id' => Employee::factory()->create()->id]);
        w3ActingAs(w3User(Role::Hr));

        $this->deleteJson("/api/v1/schedule-overrides/{$override->id}")->assertNoContent();

        expect(ScheduleOverride::query()->count())->toBe(0)
            ->and(ScheduleOverrideTarget::query()->count())->toBe(0);
    });

    it('is forbidden without schedules.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->deleteJson('/api/v1/schedule-overrides/'.ScheduleOverride::factory()->create()->id)->assertForbidden();
    })->with([...w3PlainRoles()]);

    it('requires authentication', function () {
        $this->deleteJson('/api/v1/schedule-overrides/'.ScheduleOverride::factory()->create()->id)->assertUnauthorized();
    });
});
