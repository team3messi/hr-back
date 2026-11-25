<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/helpers.php';

/*
 * H-32 edit (agreed rule): an edit of an APPLIED override touching worked hours is stored as a proposal; the applied
 * version keeps applying until another approver accepts it.
 */
beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
    $this->lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
    $this->department = Department::factory()->create();
    $this->other = Department::factory()->create();
    $this->colleague = Employee::factory()->inDepartment($this->department)->create();
    $this->moved = Employee::factory()->inDepartment($this->other)->create();
    $this->hr1 = userWithRoleList(Role::Hr);
    $this->hr2 = userWithRoleList(Role::Hr);

    actingAsUser($this->hr1);
    $this->id = $this->postJson('/api/v1/schedule-overrides', [
        'work_schedule_id' => $this->lenient->id, 'name_ar' => 'دوام', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-30',
        'applies_to_everyone' => false, 'department_ids' => [$this->department->id],
    ])->assertStatus(202)->json('data.id');
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertOk();
});

function pcOn($test, Employee $employee, string $date): ?string
{
    actingAsUser($test->hr2);

    return $test->getJson("/api/v1/employees/{$employee->id}/schedule?date={$date}")->assertOk()->json('data.override.id');
}

it('stores the edit as a proposal and keeps the applied version until a second person approves it', function () {
    actingAsUser($this->hr1);
    $r = $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['department_ids' => [$this->other->id]])->assertStatus(202)
        ->assertJsonPath('data.changes_pending', true)
        ->assertJsonPath('data.pending_changes.department_ids', [$this->other->id])
        ->assertJsonPath('data.approval_status', 'approved');
    expect($r->json('data.abilities.approve'))->toBeFalse(); // the requester

    expect(pcOn($this, $this->colleague, '2026-11-16'))->toBe($this->id)
        ->and(pcOn($this, $this->moved, '2026-11-16'))->toBeNull();

    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertForbidden();
    $this->deleteJson("/api/v1/schedule-overrides/{$this->id}")->assertUnprocessable();

    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$this->id}/approve")->assertOk()
        ->assertJsonPath('data.changes_pending', false)
        ->assertJsonPath('data.pending_changes', null);

    expect(pcOn($this, $this->colleague, '2026-11-16'))->toBeNull()
        ->and(pcOn($this, $this->moved, '2026-11-16'))->toBe($this->id);
    expect(AuditLog::query()->where('subject_id', $this->id)->get()->pluck('meta.operation')->all())
        ->toContain('override_changes_requested')->toContain('override_changes_approved');
});

it('replaces the proposal with a newer edit', function () {
    actingAsUser($this->hr1);
    $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['ends_on' => '2026-11-25'])->assertStatus(202);
    $this->patchJson("/api/v1/schedule-overrides/{$this->id}", ['ends_on' => '2026-11-27'])->assertStatus(202)
        ->assertJsonPath('data.pending_changes.ends_on', '2026-11-27')
        ->assertJsonPath('data.ends_on', '2026-11-30');
});

it('edits a future-only applied override directly', function () {
    actingAsUser($this->hr1);
    $future = $this->postJson('/api/v1/schedule-overrides', [
        'work_schedule_id' => $this->lenient->id, 'name_ar' => 'دوام', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-05',
        'applies_to_everyone' => false, 'department_ids' => [$this->department->id],
    ])->assertCreated()->json('data.id');

    $this->patchJson("/api/v1/schedule-overrides/{$future}", ['ends_on' => '2026-12-04'])->assertOk()
        ->assertJsonPath('data.ends_on', '2026-12-04')->assertJsonPath('data.changes_pending', false);
});
