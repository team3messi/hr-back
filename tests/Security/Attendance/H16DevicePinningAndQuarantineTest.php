<?php

declare(strict_types=1);

/*
 * Security spec: H-16 (owner): "Yes, both (/32 per device + quarantine in code, VPN or reverse proxy
 * in deployment)." Code part only (the deployment part is a pre-launch checklist item, docs/SECURITY.md §4):
 * (a) a device's allow-list holds single addresses only (IPv4 /32, IPv6 /128): a range is refused (422) on create and
 * on update, so no other host behind the office NAT range can push;
 * (b) device punches older than the correction window (setting attendance_correction_window_working_days) are
 * QUARANTINED: the device still gets "OK" (or it re-sends forever), but the punch is not applied: it is not among
 * the employee's punches (GET employees/{id}/attendance/punches as HR) until HR releases it.
 * Tagged tests FAIL on d2b4500; the untagged guard (a fresh punch from the device's own address applies) passes.
 * NOTE: G-04b (Attendance/DevicePushExploitsTest.php) counts attendance_punches rows with source=device for the
 * back-dated day; if the quarantine is stored in attendance_punches, tell the security review so G-04b is re-aligned.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

beforeEach(function () {
    config(['hr.attendance.device_push_enabled' => true]); // /iclock is off by default (G-04 DEFERRED); these specs document the decided rules
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 09:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
});

function h16Push(string $ip, string $body)
{
    return test()->call('POST', '/iclock/cdata?SN=CQZ7231560001&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => $ip], $body);
}

it('H-16 (a): a device allow-list cannot contain an address range', function () {
    Sanctum::actingAs($this->hr);

    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'RANGE1', 'name' => 'Entrance', 'allowed_ips' => ['203.0.113.0/24']])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_ips.0');

    $device = AttendanceDevice::factory()->create(['serial_number' => 'ONE1', 'allowed_ips' => ['203.0.113.10']]);
    $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['allowed_ips' => ['2001:db8:1::/48']])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_ips.0');
});

it('H-16 (b): a back-dated device punch is quarantined, not applied, and the device still gets OK', function () {
    AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560001', 'allowed_ips' => ['203.0.113.10']]);
    $employee = Employee::factory()->create(['fingerprint_id' => '101']);

    h16Push('203.0.113.10', "101\t2026-09-21 07:55:00\t0\t1\t0\t0\t0\n")->assertOk()->assertSeeText('OK');

    Sanctum::actingAs($this->hr);
    $punches = $this->getJson("/api/v1/employees/{$employee->id}/attendance/punches?from=2026-09-21&to=2026-09-21")->assertOk()->json('data');
    expect($punches)->toBeEmpty('H-16: the 60-day-old device punch was applied');
});

it('H-16 guard: a fresh punch from the device\'s own address is applied', function () {
    AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560001', 'allowed_ips' => ['203.0.113.10']]);
    $employee = Employee::factory()->create(['fingerprint_id' => '101']);

    h16Push('203.0.113.10', "101\t2026-11-22 07:55:00\t0\t1\t0\t0\t0\n")->assertOk();

    Sanctum::actingAs($this->hr);
    expect($this->getJson("/api/v1/employees/{$employee->id}/attendance/punches?from=2026-11-22&to=2026-11-22")->assertOk()->json('data'))->toHaveCount(1);
});
