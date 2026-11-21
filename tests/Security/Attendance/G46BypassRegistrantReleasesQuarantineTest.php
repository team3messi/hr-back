<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (re-verification of G-46). Scenario: HR1 registers a rogue device (pending), pushes punches for
 * a COLLEAGUE (quarantined as device_pending, as G-46 requires), then releases them HIMSELF through the quarantine review
 * (single release or release-batch: allowed for any HR member except on their OWN punches). The colleague's forged
 * punches are applied without any second person. Safe: punches quarantined because their device is pending can only be
 * released by approving the device (by a second person), or the releaser must differ from the device's registrant /
 * last IP changer: 403/422, and the punch stays unapplied.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

it('G-46 bypass: the registrant of a pending device cannot release the punches it delivered', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    config(['hr.attendance.device_push_enabled' => true]);
    $this->travelTo('2026-11-22 08:00:00');
    $w = CoreWorld::build();
    $w->colleague->employee->update(['fingerprint_id' => '101']);

    Sanctum::actingAs($w->hr);
    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'ROGUE-2', 'name' => 'Branch', 'allowed_ips' => ['198.51.100.8']])->assertCreated();
    $device = AttendanceDevice::query()->where('serial_number', 'ROGUE-2')->firstOrFail();
    app('auth')->forgetGuards();
    $this->call('POST', '/iclock/cdata?SN=ROGUE-2&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.8'], "101\t2026-11-22 07:55:00\t0\t1\t0\t0\t0\n")->assertOk();
    $punch = AttendancePunch::query()->where('fingerprint_id', '101')->firstOrFail();

    Sanctum::actingAs($w->hr);
    $single = $this->postJson("/api/v1/attendance/quarantined-punches/{$punch->id}/release", ['reason' => 'ok'])->status();
    $batch = $this->postJson('/api/v1/attendance/quarantined-punches/release-batch', ['device_id' => $device->id, 'reason' => 'ok']);

    expect(AttendancePunch::query()->whereKey($punch->id)->whereNull('quarantined_at')->exists()
        || $punch->fresh()->quarantine_released_at !== null)->toBeFalse("G-46: the registrant released the forged punch (single {$single}, batch {$batch->status()})");
});
