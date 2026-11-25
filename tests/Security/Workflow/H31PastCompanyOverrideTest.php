<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: H-31 (owner, DECIDED): "a company-wide schedule override (applies_to_everyone=true)
 * for FUTURE dates is allowed for one HR member, audited (not self-targeting). A company-wide override covering PAST
 * dates (it would erase lateness / absences already recorded, the HR member's own included) needs a SECOND person
 * (another HR member, or the CEO/Deputy)." Written from docs/security/audit-2026-11.md only.
 *
 * CONTRACT fixed here:
 * POST /schedule-overrides (or PATCH) with applies_to_everyone=true and a date range that includes a date before
 * today → 202 {data: {id, approval_status: "pending"}}; while pending it is NOT applied (GET employees/{id}/schedule
 * for a covered past date shows no override). A PATCH that moves an everyone-override into the past also goes pending.
 * POST /schedule-overrides/{override}/approve → 200 by another HR member, the CEO or the Deputy; 403 for the requester.
 * Future-only everyone-overrides are applied at once (201), as today.
 * Tagged tests FAIL on the working tree; the untagged guard passes.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00'); // Sunday
    $this->seed(RolesAndPermissionsSeeder::class);
    ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
    $this->lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
    $this->employee = Employee::factory()->create();
    $this->hr1 = userWithRoleList(Role::Hr);
    $this->hr2 = userWithRoleList(Role::Hr);
});

function h31Payload($test, string $from, string $to): array
{
    return ['work_schedule_id' => $test->lenient->id, 'name_ar' => 'دوام', 'name_en' => 'Short day', 'starts_on' => $from, 'ends_on' => $to, 'applies_to_everyone' => true];
}

function h31OverrideOn($test, string $date): ?string
{
    actingAsUser($test->hr2);

    return $test->getJson("/api/v1/employees/{$test->employee->id}/schedule?date={$date}")->assertOk()->json('data.override.id');
}

it('H-31: a single HR member\'s company-wide override covering past dates waits for a second person', function () {
    actingAsUser($this->hr1);
    $r = $this->postJson('/api/v1/schedule-overrides', h31Payload($this, '2026-11-15', '2026-11-30'));
    expect($r->status())->toBe(202, 'H-31: expected a pending approval (202), got '.$r->status())
        ->and($r->json('data.approval_status'))->toBe('pending');
    $id = $r->json('data.id');

    expect(h31OverrideOn($this, '2026-11-16'))->toBeNull('H-31: the pending past override was applied');

    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertForbidden(); // never the requester
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();

    expect(h31OverrideOn($this, '2026-11-16'))->toBe($id);
});

it('H-31: moving an existing company-wide override into the past also needs a second person', function () {
    $override = ScheduleOverride::factory()->create(['work_schedule_id' => $this->lenient->id, 'applies_to_everyone' => true, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-10']);
    actingAsUser($this->hr1);

    $r = $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['starts_on' => '2026-11-10']);
    expect($r->status())->toBe(202, 'H-31: expected a pending approval (202), got '.$r->status());
    expect(h31OverrideOn($this, '2026-11-16'))->toBeNull('H-31: the edit into the past was applied');
});

it('H-31: the CEO may approve a pending past company-wide override', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h31Payload($this, '2026-11-15', '2026-11-30'))->json('data.id');

    actingAsUser(userWithRoleList(Role::Ceo));
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();
});

it('H-31 guard: a future-only company-wide override is applied at once by one HR member', function () {
    actingAsUser($this->hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', h31Payload($this, '2026-11-25', '2026-11-30'))->assertCreated()->json('data.id');

    expect(h31OverrideOn($this, '2026-11-25'))->toBe($id);
});
