<?php

declare(strict_types=1);

/*
 * BYPASS PROBES (security review, re-verification of the developer round 3: H-32/H-33 deletion pending). Target: tests/Security/Workflow/.
 * Attempts to get around "deleting a past / started override needs a second person":
 * (1) while the deletion is pending: PATCH or DELETE again → 422; the requester's approve → 403.
 * (2) shrinking an applied past override to future-only dates by PATCH (then deleting it at once): the PATCH itself
 * changes past coverage, so it must wait (202) and the past dates stay covered.
 * (3) removing the department target from an applied past override by PATCH: same, 202 and still applied.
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
    $this->other = Department::factory()->create();
    $this->colleague = Employee::factory()->inDepartment($this->department)->create();
    $this->hr1 = userWithRoleList(Role::Hr);
    $this->hr2 = userWithRoleList(Role::Hr);

    // An applied past override for the department (created by hr1, approved by hr2).
    actingAsUser($this->hr1);
    $this->id = $this->postJson('/api/v1/schedule-overrides', [
        'work_schedule_id' => $this->lenient->id, 'name_ar' => 'دوام', 'name_en' => 'Short day', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-30',
        'applies_to_everyone' => false, 'department_ids' => [$this->department->id],
    ])->assertStatus(202)->json('data.id');
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertOk();
});

function h32bOn($test, string $date): ?string
{
    actingAsUser($test->hr2);

    return $test->getJson("/api/v1/employees/{$test->colleague->id}/schedule?date={$date}")->assertOk()->json('data.override.id');
}

it('BYPASS H-32 delete: while a deletion is pending, PATCH and a second DELETE are refused and the requester cannot approve', function () {
    actingAsUser($this->hr1);
    expect($this->deleteJson("/api/v1/schedule-overrides/{$this->id}")->status())->toBe(202);
    expect($this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['ends_on' => '2026-11-25'])->status())->toBe(422);
    expect($this->deleteJson("/api/v1/schedule-overrides/{$this->id}")->status())->toBe(422);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertForbidden();
    expect(h32bOn($this, '2026-11-16'))->toBe($this->id);
});

it('BYPASS H-32: shrinking an applied past override to future-only dates waits for a second person', function () {
    actingAsUser($this->hr1);
    $r = $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['starts_on' => '2026-11-25']);
    expect($r->status())->toBe(202, 'BYPASS H-32: the past coverage was removed at once ('.$r->status().')');
    expect(h32bOn($this, '2026-11-16'))->toBe($this->id, 'BYPASS H-32: the past date lost its override without a second person');
});

it('BYPASS H-32: removing the department target from an applied past override waits for a second person', function () {
    actingAsUser($this->hr1);
    $r = $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['department_ids' => [$this->other->id]]);
    expect($r->status())->toBe(202, 'BYPASS H-32: a target was removed from a past override at once ('.$r->status().')');
    expect(h32bOn($this, '2026-11-16'))->toBe($this->id, 'BYPASS H-32: the removed target lost its past override without a second person');
});

it('H-32 edit guard: the pending change applies only when ANOTHER person approves it; DELETE meanwhile is refused', function () {
    actingAsUser($this->hr1);
    $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['starts_on' => '2026-11-25'])->assertStatus(202);
    expect($this->deleteJson("/api/v1/schedule-overrides/{$this->id}")->status())->toBe(422);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertForbidden();
    expect(h32bOn($this, '2026-11-16'))->toBe($this->id);

    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertOk();
    expect(h32bOn($this, '2026-11-16'))->toBeNull('the approved change was not applied')
        ->and(h32bOn($this, '2026-11-26'))->toBe($this->id);
});

it('BYPASS H-32 edit: a proposal re-submitted by a second HR member cannot then be approved by that same member', function () {
    actingAsUser($this->hr1);
    $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['starts_on' => '2026-11-25'])->assertStatus(202);
    actingAsUser($this->hr2); // replaces the proposal: hr2 is now its requester
    $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['starts_on' => '2026-11-26'])->assertStatus(202);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertForbidden();
    expect(h32bOn($this, '2026-11-16'))->toBe($this->id);
});
