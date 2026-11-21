<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). H-16 quarantine review (owner, DECIDED §6.3):
 *  (1) HR releases or voids quarantined punches but NEVER their own (403 / skipped); with no other HR member, the CEO or
 *      the Deputy CEO may; every release / void is audited.
 *  (2) Outages are common (the device buffers and pushes late): HR releases a quarantined BATCH from one device in one
 *      action, audited as ONE batch event listing the ids, still excluding their own punches (they stay quarantined and
 *      are reported as skipped); the quarantine list shows the device's offline period next to the batch. Released
 *      punches are applied (attendance recalculated). Non-HR → 403.
 *
 * CONTRACT (existing single endpoints are slave2's; the batch and the offline period are fixed here):
 *   POST /api/v1/attendance/quarantined-punches/{punch}/release|void {reason}          (existing)
 *   POST /api/v1/attendance/quarantined-punches/release-batch {device_id, reason}
 *        → 200 {data: {released: [punch ids], skipped: [punch ids]}}; one audit_logs row lists every released id.
 *   GET  /api/v1/attendance/quarantined-punches?device_id=… → meta.offline_period = {from, to}: from = the device's last
 *        contact before the reconnection, to = the reconnection (the push that delivered the buffered punches).
 * Tagged tests FAIL on d2b4500 (no quarantine at all).
 */

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Models\AuditLog;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    config(['hr.attendance.device_push_enabled' => true]); // /iclock is off by default (G-04 DEFERRED); these specs document the decided rules
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup(); // roles + a company work schedule (so released punches produce computed days)
    $this->travelTo('2026-11-10 08:00:00');
    $this->device = AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560001', 'allowed_ips' => ['203.0.113.10'], 'last_seen_at' => now()]);

    $this->hr = tap(User::factory()->forEmployee(Employee::factory()->create(['fingerprint_id' => '900']))->create())->assignRole(['employee', 'hr']);
    $this->hr2 = tap(User::factory()->forEmployee(Employee::factory()->create(['fingerprint_id' => '901']))->create())->assignRole(['employee', 'hr']);
    $this->worker = Employee::factory()->create(['fingerprint_id' => '101']);

    // 12 days of outage; the device reconnects and pushes its buffer (beyond the 3-working-day window → quarantined).
    $this->travelTo('2026-11-22 09:00:00');
    $body = "101\t2026-11-10 07:55:00\t0\t1\t0\t0\t0\n101\t2026-11-11 07:58:00\t0\t1\t0\t0\t0\n900\t2026-11-11 08:02:00\t0\t1\t0\t0\t0\n";
    $this->call('POST', '/iclock/cdata?SN=CQZ7231560001&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '203.0.113.10'], $body)->assertOk();
});

function h16q(string $fingerprint): AttendancePunch
{
    return AttendancePunch::query()->where('fingerprint_id', $fingerprint)->where('source', 'device')->orderBy('punched_at')->firstOrFail();
}

it('H-16 (1): an HR member cannot release or void their own quarantined punch', function () {
    $own = h16q('900');
    Sanctum::actingAs($this->hr);

    $this->postJson("/api/v1/attendance/quarantined-punches/{$own->id}/release", ['reason' => 'mine'])->assertForbidden();
    $this->postJson("/api/v1/attendance/quarantined-punches/{$own->id}/void", ['reason' => 'mine'])->assertForbidden();
});

it('H-16 (1): with no other HR member, the CEO or Deputy CEO may release an HR member\'s punch', function () {
    $this->hr2->update(['is_active' => false]); // the only other HR member is gone
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    Sanctum::actingAs($ceo);

    $this->postJson('/api/v1/attendance/quarantined-punches/'.h16q('900')->id.'/release', ['reason' => 'device outage'])->assertOk();
});

it('H-16 (1): every single release or void is audited', function () {
    $release = h16q('101');
    $void = AttendancePunch::query()->where('fingerprint_id', '101')->orderByDesc('punched_at')->firstOrFail();
    $before = AuditLog::query()->pluck('id')->all();
    Sanctum::actingAs($this->hr);

    $this->postJson("/api/v1/attendance/quarantined-punches/{$release->id}/release", ['reason' => 'device outage'])->assertOk();
    $this->postJson("/api/v1/attendance/quarantined-punches/{$void->id}/void", ['reason' => 'duplicate'])->assertOk();

    $ids = AuditLog::query()->whereNotIn('id', $before)->pluck('subject_id')->all();
    expect($ids)->toContain($release->id)->toContain($void->id);
});

it('H-16 (2): HR releases a device batch in one action: own punches skipped, one audit row lists the released ids, days recalculated', function () {
    Sanctum::actingAs($this->hr);
    $before = AuditLog::query()->pluck('id')->all();

    $r = $this->postJson('/api/v1/attendance/quarantined-punches/release-batch', ['device_id' => $this->device->id, 'reason' => 'Device offline 10–22 Nov'])->assertOk();

    $workerIds = AttendancePunch::query()->where('fingerprint_id', '101')->pluck('id')->sort()->values()->all();
    $own = h16q('900');
    expect(collect($r->json('data.released'))->sort()->values()->all())->toBe($workerIds)
        ->and($r->json('data.skipped'))->toBe([$own->id])
        ->and($own->fresh()->quarantine_released_at)->toBeNull('H-16: the HR member\'s own punch left quarantine');

    $batchRow = AuditLog::query()->whereNotIn('id', $before)->get()
        ->first(fn (AuditLog $row): bool => collect($workerIds)->every(fn (string $id): bool => str_contains(json_encode([$row->old_values, $row->new_values, $row->meta]) ?: '', $id)));
    expect($batchRow)->not->toBeNull('H-16: no single audit row lists the released batch');

    expect(AttendanceDay::query()->where('employee_id', $this->worker->id)->whereDate('date', '2026-11-10')->value('first_in'))
        ->not->toBeNull('H-16: the released punch was not applied to the attendance day');
});

it('H-16 (2): the quarantine list shows the device offline period next to the batch', function () {
    Sanctum::actingAs($this->hr);
    $period = $this->getJson("/api/v1/attendance/quarantined-punches?device_id={$this->device->id}")->assertOk()->json('meta.offline_period');

    expect($period)->toBeArray('H-16: meta.offline_period missing')
        ->and(Carbon::parse($period['from'] ?? '1970-01-01')->equalTo(Carbon::parse('2026-11-10 08:00:00')))->toBeTrue()
        ->and(Carbon::parse($period['to'] ?? '1970-01-01')->equalTo(Carbon::parse('2026-11-22 09:00:00')))->toBeTrue();
});

it('H-16 (1)(2): non-HR users cannot list, release, void or batch-release', function () {
    $plain = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    $sa = tap(User::factory()->create())->assignRole('system_admin');
    $punch = h16q('101');

    foreach ([$plain, $sa] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/attendance/quarantined-punches')->assertForbidden();
        $this->postJson("/api/v1/attendance/quarantined-punches/{$punch->id}/release", ['reason' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/attendance/quarantined-punches/{$punch->id}/void", ['reason' => 'x'])->assertForbidden();
        $this->postJson('/api/v1/attendance/quarantined-punches/release-batch', ['device_id' => $this->device->id, 'reason' => 'x'])->assertForbidden();
    }
});
