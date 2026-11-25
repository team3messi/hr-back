<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Low items). Target: tests/Security/Workflow/.
 * H-33 (owner, DECIDED, docs/security/audit-2026-11.md §8.3 #8): "an override starting TODAY counts as past once the workday has
 * started for ANY of its targets (by their schedule's start time today). Created before the start of work: applies at
 * once. Created after: needs a second person, like H-32."
 * Today's code (Calendar/Actions/SaveScheduleOverride.php applyApprovalRule) treats only dates BEFORE today as past
 * (`starts_on < startOfDay`), so at 10:00 one HR member can erase this morning's lateness at once (201).
 * Scenario: 2026-11-22 (Sunday, a working day), company schedule 08:00–16:00. A department colleague's workday started at
 * 08:00; a "late" employee has their own schedule 11:00–17:00.
 * SAFE BEHAVIOUR / CONTRACT (H-31 / H-32's): 202 {data: {id, approval_status: "pending"}}; not applied while pending
 * (GET employees/{id}/schedule?date=today shows no override); POST /schedule-overrides/{id}/approve → 403 for the
 * requester, 200 for another HR member; then applied. Before the first target's start time: 201, applied at once.
 * Tagged tests FAIL today (201/200 instead of 202); the guards pass.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
    $this->lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
    $this->department = Department::factory()->create();
    $this->colleague = Employee::factory()->inDepartment($this->department)->create();
    $this->late = Employee::factory()->create();
    ScheduleAssignment::factory()->forEmployee($this->late)->create(['work_schedule_id' => WorkSchedule::factory()->withHours('11:00', '17:00')->create()->id]);
    $this->hr1 = userWithRoleList(Role::Hr); // works elsewhere: not self-targeting
    $this->hr2 = userWithRoleList(Role::Hr);
});

function h33Payload($test, array $targets, string $from, string $to, bool $everyone = false): array
{
    return ['work_schedule_id' => $test->lenient->id, 'name_ar' => 'دوام', 'name_en' => 'Short day', 'starts_on' => $from, 'ends_on' => $to, 'applies_to_everyone' => $everyone, ...$targets];
}

function h33OverrideOn($test, Employee $employee, string $date): ?string
{
    actingAsUser($test->hr2);

    return $test->getJson("/api/v1/employees/{$employee->id}/schedule?date={$date}")->assertOk()->json('data.override.id');
}

it('H-33: an override starting today, created after the workday started, waits for a second person, then applies', function () {
    actingAsUser($this->hr1);
    $r = $this->postJson('/api/v1/schedule-overrides', h33Payload($this, ['department_ids' => [$this->department->id]], '2026-11-22', '2026-11-24'));
    expect($r->status())->toBe(202, 'H-33: expected a pending approval (202) at 10:00 for a workday that started at 08:00, got '.$r->status())
        ->and($r->json('data.approval_status'))->toBe('pending');
    $id = $r->json('data.id');
    expect(h33OverrideOn($this, $this->colleague, '2026-11-22'))->toBeNull('H-33: the pending override was applied today');

    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertForbidden();
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();
    expect(h33OverrideOn($this, $this->colleague, '2026-11-22'))->toBe($id);
});

it('H-33: a company-wide override starting today, created after the workday started, waits for a second person', function () {
    actingAsUser($this->hr1);
    $r = $this->postJson('/api/v1/schedule-overrides', h33Payload($this, [], '2026-11-22', '2026-11-22', everyone: true));
    expect($r->status())->toBe(202, 'H-33: expected 202 for a company-wide override of today at 10:00, got '.$r->status());
    expect(h33OverrideOn($this, $this->colleague, '2026-11-22'))->toBeNull('H-33: the pending override was applied today');
});

it('H-33: ANY started target is enough (one target starts at 08:00, the other at 11:00)', function () {
    actingAsUser($this->hr1);
    $r = $this->postJson('/api/v1/schedule-overrides', h33Payload($this, ['employee_ids' => [$this->late->id, $this->colleague->id]], '2026-11-22', '2026-11-23'));
    expect($r->status())->toBe(202, 'H-33: expected 202 because the colleague\'s workday started at 08:00, got '.$r->status());
});

it('H-33: moving a future override to start today, after the workday started, waits for a second person', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h33Payload($this, ['department_ids' => [$this->department->id]], '2026-11-25', '2026-11-26'))->assertCreated()->json('data.id');

    $r = $this->patchJson("/api/v1/schedule-overrides/{$id}", ['starts_on' => '2026-11-22']);
    expect($r->status())->toBe(202, 'H-33: expected 202 for an edit that now starts today at 10:00, got '.$r->status());
    expect(h33OverrideOn($this, $this->colleague, '2026-11-22'))->toBeNull('H-33: the edit into today was applied');
});

it('H-33 guard: an override for today created before the start of work applies at once', function () {
    $this->travelTo('2026-11-22 07:00:00');
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h33Payload($this, ['department_ids' => [$this->department->id]], '2026-11-22', '2026-11-24'))->assertCreated()->json('data.id');

    expect(h33OverrideOn($this, $this->colleague, '2026-11-22'))->toBe($id);
});

it('H-33 guard: at 10:00 an override for today whose only target starts at 11:00 applies at once', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h33Payload($this, ['employee_ids' => [$this->late->id]], '2026-11-22', '2026-11-22'))->assertCreated()->json('data.id');

    expect(h33OverrideOn($this, $this->late, '2026-11-22'))->toBe($id);
});

/*
 * H-33 edge (owner, DECIDED): an override starting today when NO target's workday has started (all off today) applies at
 * once, like a future override.
 */
it('H-33 edge guard: an override for today whose targets are all off today applies at once', function () {
    $offDay = WorkSchedule::factory()->withHours('08:00', '16:00', [6, 1, 2, 3, 4])->create(); // Sunday (today) is off
    $team = Department::factory()->create();
    $off = Employee::factory()->inDepartment($team)->create();
    ScheduleAssignment::factory()->forEmployee($off)->create(['work_schedule_id' => $offDay->id, 'effective_from' => '2000-01-01']);
    actingAsUser(userWithRoleList(Role::Hr));

    $status = $this->postJson('/api/v1/schedule-overrides', [
        'work_schedule_id' => WorkSchedule::factory()->withHours('12:00', '13:00')->create()->id,
        'name_ar' => 'دوام', 'starts_on' => now()->toDateString(), 'ends_on' => now()->toDateString(),
        'applies_to_everyone' => false, 'employee_ids' => [$off->id],
    ])->status();
    expect($status)->toBe(201);
});
