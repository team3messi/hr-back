<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Attendance/). EXPECTED TO PASS (confirms the fix).
 * H-16 (a): IpAllowList::problem (Attendance/Services/DevicePush/IpAllowList.php:20-46) / allows (:55-73).
 * Tries range forms on create AND PATCH (mapped-IPv6 range, /31, /0, ::/0, padded, leading-zero) and a push from a
 * NAT neighbour to a device whose LEGACY stored allow-list is a /24 (allows() must ignore stored ranges).
 * Also an IPv4-mapped client (::ffff:203.0.113.10) against a single 203.0.113.10 entry is accepted (guard).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

beforeEach(function () {
    config(['hr.attendance.device_push_enabled' => true]); // /iclock is off by default (G-04 DEFERRED); these specs document the decided rules
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 09:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
});

it('H-16 (a) bypass: no CIDR form of a range is accepted on create or update', function () {
    Sanctum::actingAs($this->hr);
    $device = AttendanceDevice::factory()->create(['serial_number' => 'ONE1', 'allowed_ips' => ['203.0.113.10']]);

    foreach (['::ffff:203.0.113.0/120', '203.0.113.10/31', '0.0.0.0/0', '::/0', ' 203.0.113.0/24 ', '203.0.113.010', '203.0.113.0/024'] as $i => $entry) {
        $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'R'.$i, 'name' => 'x', 'allowed_ips' => [$entry]])
            ->assertUnprocessable();
        $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['allowed_ips' => ['203.0.113.10', $entry]])
            ->assertUnprocessable();
    }
    expect($device->fresh()->allowed_ips)->toBe(['203.0.113.10']);
});

it('H-16 (a) bypass: a legacy range in the stored allow-list never admits a NAT neighbour', function () {
    AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560001', 'allowed_ips' => ['203.0.113.0/24']]);
    Employee::factory()->create(['fingerprint_id' => '101']);

    $this->call('POST', '/iclock/cdata?SN=CQZ7231560001&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '203.0.113.57'], "101\t2026-11-22 07:55:00\t0\t1\t0\t0\t0\n");

    expect(AttendancePunch::query()->count())->toBe(0);
});

it('H-16 (a) guard: an IPv4-mapped client matches its single IPv4 entry', function () {
    AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560001', 'allowed_ips' => ['203.0.113.10']]);
    Employee::factory()->create(['fingerprint_id' => '101']);

    $this->call('POST', '/iclock/cdata?SN=CQZ7231560001&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '::ffff:203.0.113.10'], "101\t2026-11-22 07:55:00\t0\t1\t0\t0\t0\n")->assertOk();

    expect(AttendancePunch::query()->count())->toBe(1);
});
