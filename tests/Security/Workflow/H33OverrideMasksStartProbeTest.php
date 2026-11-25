<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of H-33). Target: tests/Security/Workflow/ (next to H33TodayOverrideAfterWorkStartTest).
 * Fix: Calendar/Actions/SaveScheduleOverride.php:103 + anyWorkdayStarted :150. "Started" is computed with
 * WorkCalendar::hoursFor = scheduleFor, which INCLUDES the already-applied overrides (WorkCalendar.php:180),
 * among them the very override being edited (its old stored state).
 * Scenario: at 10:00 one HR member creates an override for TODAY for `late` (own schedule 11:00–17:00, not started yet:
 * legitimately applied at once, 201) whose schedule starts at 23:00. From then on, today's effective start of `late`
 * is 23:00, so at 12:00 (after late's real workday began at 11:00) the same HR member PATCHes the override's schedule
 * to 08:00–16:00 / 12:00–13:00 and it applies at once: one person rewrote hours already worked. Same with a second
 * override created at 12:00 for the same target.
 * SAFE: "started" judged on the target's schedule WITHOUT the override being saved (assigned schedule, or at least not
 * the edited override): the PATCH / the new override answers 202 pending.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00'); // Sunday, a working day
    $this->seed(RolesAndPermissionsSeeder::class);
    ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
    $this->late = Employee::factory()->create();
    ScheduleAssignment::factory()->forEmployee($this->late)->create(['work_schedule_id' => WorkSchedule::factory()->withHours('11:00', '17:00')->create()->id]);
    $this->night = WorkSchedule::factory()->withHours('23:00', '23:30')->create();
    $this->lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
    $this->hr1 = userWithRoleList(Role::Hr);
});

function h33bCreate($test, string $scheduleId): TestResponse
{
    return $test->postJson('/api/v1/schedule-overrides', ['work_schedule_id' => $scheduleId, 'name_ar' => 'دوام', 'name_en' => 'Day',
        'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22', 'applies_to_everyone' => false, 'employee_ids' => [$test->late->id]]);
}

it('H-33 bypass: an applied late-start override hides the real start, so a later edit applies at once', function () {
    actingAsUser($this->hr1);
    $id = h33bCreate($this, $this->night->id)->assertCreated()->json('data.id'); // 10:00 < 11:00: legitimately at once

    $this->travelTo('2026-11-22 12:00:00'); // late's real workday started at 11:00
    actingAsUser($this->hr1);
    $status = $this->patchJson("/api/v1/schedule-overrides/{$id}", ['work_schedule_id' => $this->lenient->id])->status();

    expect($status)->toBe(202, "H-33 bypass: edit of today's hours after work start applied at once ({$status})");
});

it('H-33 bypass: an applied late-start override hides the real start for a second override too', function () {
    actingAsUser($this->hr1);
    h33bCreate($this, $this->night->id)->assertCreated();

    $this->travelTo('2026-11-22 12:00:00');
    actingAsUser($this->hr1);
    $status = h33bCreate($this, $this->lenient->id)->status();

    expect($status)->toBe(202, "H-33 bypass: a second override for today after work start applied at once ({$status})");
});

/*
 * Scenario 3 (removed targets): anyWorkdayStarted looks only at the NEW targets. At 07:00 an override for today covers
 * a colleague (base 08:00) and `later` (base 13:00) with 12:00–13:00 (applied at once, before work). At 10:00 the same HR
 * member removes the colleague: the colleague's started day silently reverts from 12:00 to 08:00 (two hours of
 * lateness created retroactively), and the check only sees `later` (not started) → applied at once.
 * SAFE: targets removed (or added) whose workday started count too → 202 pending.
 */
it('H-33 bypass: removing a started target from today\'s override applies at once', function () {
    $this->travelTo('2026-11-22 07:00:00');
    $colleague = Employee::factory()->create(); // company schedule 08:00–16:00
    $later = Employee::factory()->create();
    ScheduleAssignment::factory()->forEmployee($later)->create(['work_schedule_id' => WorkSchedule::factory()->withHours('13:00', '17:00')->create()->id]);
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', ['work_schedule_id' => $this->lenient->id, 'name_ar' => 'دوام', 'name_en' => 'Day',
        'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22', 'applies_to_everyone' => false, 'employee_ids' => [$colleague->id, $later->id]])
        ->assertCreated()->json('data.id');

    $this->travelTo('2026-11-22 10:00:00');
    actingAsUser($this->hr1);
    $status = $this->patchJson("/api/v1/schedule-overrides/{$id}", ['employee_ids' => [$later->id]])->status();

    expect($status)->toBe(202, "H-33 bypass: removing a started target applied at once ({$status})");
});

/*
 * Scenario 4 (DELETE, H-32/H-33 adjacent, pre-existing): DELETE schedule-overrides/{id} (Calendar/Actions/
 * DeleteScheduleOverride.php:12) has no approval rule: one HR member deletes an approved override that covers today
 * after work started (or a past date), which rewrites hours already worked (e.g. a stricter 07:00 start → base 08:00
 * erases lateness). SAFE (by analogy with H-32 "any change touching the past waits for a second person"): 202 pending
 * deletion, or 422; the override still applies today. Owner question if the project finds no decision on deletions.
 */
it('H-33 bypass: deleting today\'s applied override after work started takes effect at once', function () {
    $this->travelTo('2026-11-22 06:00:00');
    $colleague = Employee::factory()->create();
    actingAsUser($this->hr1);
    $early = WorkSchedule::factory()->withHours('07:00', '16:00')->create();
    $id = $this->postJson('/api/v1/schedule-overrides', ['work_schedule_id' => $early->id, 'name_ar' => 'دوام', 'name_en' => 'Day',
        'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22', 'applies_to_everyone' => false, 'employee_ids' => [$colleague->id]])
        ->assertCreated()->json('data.id');

    $this->travelTo('2026-11-22 10:00:00');
    actingAsUser($this->hr1);
    $status = $this->deleteJson("/api/v1/schedule-overrides/{$id}")->status();

    actingAsUser($this->hr1);
    $still = $this->getJson("/api/v1/employees/{$colleague->id}/schedule?date=2026-11-22")->json('data.override.id');
    expect($status !== 204 && $still === $id)->toBeTrue("H-33 bypass: today's started override deleted at once by one person ({$status})");
});
