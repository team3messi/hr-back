<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: H-32 (owner, DECIDED): "ANY schedule override that covers a past date (company-wide,
 * departments or specific employees) waits for a second person (another HR member, the CEO or the Deputy; never the
 * requester), exactly like H-31; future-only overrides apply at once." Written from docs/security/audit-2026-11.md only.
 * Scenario: one HR member creates a lenient override for a department they are not in (or for named colleagues) for last
 * week: the colleagues' lateness and absences disappear with no second person.
 * CONTRACT (H-31's): 202 {data: {id, approval_status: "pending"}}; not applied while pending (GET employees/{id}/schedule
 * shows no override for a covered past date); POST /schedule-overrides/{id}/approve → 200 by another HR member / CEO /
 * Deputy, 403 for the requester; then applied. Tagged tests FAIL on the working tree; the guard passes.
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
    $this->hr1 = userWithRoleList(Role::Hr); // works elsewhere: not self-targeting
    $this->hr2 = userWithRoleList(Role::Hr);
});

function h32Payload($test, array $targets, string $from, string $to): array
{
    return ['work_schedule_id' => $test->lenient->id, 'name_ar' => 'دوام', 'name_en' => 'Short day', 'starts_on' => $from, 'ends_on' => $to, 'applies_to_everyone' => false, ...$targets];
}

function h32OverrideOn($test, string $date): ?string
{
    actingAsUser($test->hr2);

    return $test->getJson("/api/v1/employees/{$test->colleague->id}/schedule?date={$date}")->assertOk()->json('data.override.id');
}

it('H-32: a past override for a department waits for a second person, then applies', function () {
    actingAsUser($this->hr1);
    $r = $this->postJson('/api/v1/schedule-overrides', h32Payload($this, ['department_ids' => [$this->department->id]], '2026-11-15', '2026-11-20'));
    expect($r->status())->toBe(202, 'H-32: expected a pending approval (202), got '.$r->status())
        ->and($r->json('data.approval_status'))->toBe('pending');
    $id = $r->json('data.id');
    expect(h32OverrideOn($this, '2026-11-16'))->toBeNull('H-32: the pending past override was applied');

    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertForbidden();
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();
    expect(h32OverrideOn($this, '2026-11-16'))->toBe($id);
});

it('H-32: a past override for named employees waits for a second person', function () {
    actingAsUser($this->hr1);
    $r = $this->postJson('/api/v1/schedule-overrides', h32Payload($this, ['employee_ids' => [$this->colleague->id]], '2026-11-15', '2026-11-20'));
    expect($r->status())->toBe(202, 'H-32: expected a pending approval (202), got '.$r->status());
    expect(h32OverrideOn($this, '2026-11-16'))->toBeNull('H-32: the pending past override was applied');
});

it('H-32: moving a future departmental override into the past waits for a second person', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h32Payload($this, ['department_ids' => [$this->department->id]], '2026-12-01', '2026-12-05'))->assertCreated()->json('data.id');

    $r = $this->patchJson("/api/v1/schedule-overrides/{$id}", ['starts_on' => '2026-11-15']);
    expect($r->status())->toBe(202, 'H-32: expected a pending approval (202), got '.$r->status());
    expect(h32OverrideOn($this, '2026-11-16'))->toBeNull('H-32: the edit into the past was applied');
});

it('H-32 guard: a future-only departmental override applies at once', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h32Payload($this, ['department_ids' => [$this->department->id]], '2026-11-25', '2026-11-30'))->assertCreated()->json('data.id');

    expect(h32OverrideOn($this, '2026-11-25'))->toBe($id);
});

/*
 * Owner decision (2026-11-22): DELETING a schedule override that covers a past date, or today after any target's
 * workday started, needs a second person (202 pending) like creating one; deleting a future-only override stays
 * immediate. While the deletion is pending the override keeps applying; another HR member / CEO / Deputy approves it
 * (POST schedule-overrides/{id}/approve), never the requester.
 */
it('H-32 delete: deleting an applied past override waits for a second person; the override keeps applying meanwhile', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h32Payload($this, ['department_ids' => [$this->department->id]], '2026-11-15', '2026-11-20'))->assertStatus(202)->json('data.id');
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();
    expect(h32OverrideOn($this, '2026-11-16'))->toBe($id);

    actingAsUser($this->hr1);
    expect($this->deleteJson("/api/v1/schedule-overrides/{$id}")->status())->toBe(202, 'H-32: deleting a past override took effect at once');
    expect(h32OverrideOn($this, '2026-11-16'))->toBe($id, 'H-32: the pending deletion already removed the override');

    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertForbidden();
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();
    expect(h32OverrideOn($this, '2026-11-16'))->toBeNull('H-32: the approved deletion did not remove the override');
});

it('H-32 delete: deleting an override of today after a target\'s workday started waits for a second person', function () {
    $this->travelTo('2026-11-22 07:00:00'); // before the 08:00 start: applies at once
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h32Payload($this, ['department_ids' => [$this->department->id]], '2026-11-22', '2026-11-22'))->assertCreated()->json('data.id');

    $this->travelTo('2026-11-22 10:00:00'); // the workday started at 08:00
    actingAsUser($this->hr1);
    expect($this->deleteJson("/api/v1/schedule-overrides/{$id}")->status())->toBe(202);
});

it('H-32 delete guard: deleting a future-only override stays immediate', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h32Payload($this, ['department_ids' => [$this->department->id]], '2026-11-25', '2026-11-30'))->assertCreated()->json('data.id');

    expect($this->deleteJson("/api/v1/schedule-overrides/{$id}")->status())->toBeIn([200, 204]);
});
