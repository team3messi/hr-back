<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (final re-verification of G-46 and H-31). Each asserts the SAFE behaviour.
 * G-46 (c): a pending device delivers a 60-day-old buffered punch; approving the DEVICE must not apply it: the
 * back-dated rule (H-16) still holds it in quarantine for an explicit HR review.
 * H-31 (c): a past, department-targeted override (allowed for one HR member) is switched to applies_to_everyone=true
 * by a PATCH: it becomes a company-wide override covering past dates → pending a second person (202).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

it('G-46 bypass (c): approving a device never applies a back-dated punch it delivered while pending', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    config(['hr.attendance.device_push_enabled' => true]);
    $this->travelTo('2026-11-22 08:00:00');
    $w = CoreWorld::build();
    $w->colleague->employee->update(['fingerprint_id' => '101']);

    Sanctum::actingAs($w->hr);
    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'ROGUE-3', 'name' => 'Branch', 'allowed_ips' => ['198.51.100.9']])->assertCreated();
    $device = AttendanceDevice::query()->where('serial_number', 'ROGUE-3')->firstOrFail();
    app('auth')->forgetGuards();
    $this->call('POST', '/iclock/cdata?SN=ROGUE-3&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.9'], "101\t2026-09-21 07:55:00\t0\t1\t0\t0\t0\n")->assertOk();

    Sanctum::actingAs($w->admin);
    $this->postJson("/api/v1/attendance/devices/{$device->id}/approve")->assertOk();

    expect(AttendancePunch::query()->where('fingerprint_id', '101')->whereNull('quarantined_at')->count()
        + AttendancePunch::query()->where('fingerprint_id', '101')->whereNotNull('quarantine_released_at')->count())
        ->toBe(0, 'G-46: the device approval applied a 60-day-old punch');
});

it('H-31 bypass (c): switching a past departmental override to company-wide needs a second person', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $other = Department::factory()->create();
    $override = ScheduleOverride::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('12:00', '13:00')->create()->id,
        'applies_to_everyone' => false, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-20']);
    actingAsUser(userWithRoleList(Role::Hr));
    $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['department_ids' => [$other->id]]); // allowed: not self

    $status = $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['applies_to_everyone' => true])->status();
    expect($status)->toBe(202, "H-31: switching a past override to company-wide answered {$status}");
});

/*
 * H-32 bypass (d): after a second person approves a past departmental override, the REQUESTER changes its schedule to an
 * even more lenient one. Safe: the change goes back to pending (202) and the new schedule is not applied until approved.
 */
it('H-32 bypass (d): changing the schedule of an approved past override needs a new second-person approval', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $department = Department::factory()->create();
    $hr1 = userWithRoleList(Role::Hr);
    $hr2 = userWithRoleList(Role::Hr);
    $lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
    $evenMore = WorkSchedule::factory()->withHours('12:30', '12:45')->create();

    actingAsUser($hr1);
    $id = $this->postJson('/api/v1/schedule-overrides', ['work_schedule_id' => $lenient->id, 'name_ar' => 'دوام', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-20',
        'applies_to_everyone' => false, 'department_ids' => [$department->id]])->assertStatus(202)->json('data.id');
    actingAsUser($hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();

    actingAsUser($hr1);
    expect($this->patchJson("/api/v1/schedule-overrides/{$id}", ['work_schedule_id' => $evenMore->id])->status())->toBe(202);
    $row = DB::table('schedule_overrides')->where('id', $id)->first();
    expect($row->work_schedule_id === $evenMore->id && (string) $row->approval_status === 'approved')
        ->toBeFalse('H-32: the new schedule is live without a second approval');
    // And the employee's schedule on a covered date is not the new one while pending.
    $employee = Employee::factory()->inDepartment($department)->create();
    actingAsUser($hr2);
    expect($this->getJson("/api/v1/employees/{$employee->id}/schedule?date=2026-11-16")->assertOk()->json('data.schedule.id'))->not->toBe($evenMore->id);
});
