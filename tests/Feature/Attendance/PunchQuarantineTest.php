<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/../Leave/Support/helpers.php';

/*
| Security audit G-04 / H-16: device punches outside the accepted window are quarantined until HR decides.
| Complements tests/Security/Attendance (frozen spec): future skew, the unmatched list, the own-punch filter, ranges.
*/

beforeEach(function () {
    config(['hr.attendance.device_push_enabled' => true]); // /iclock is off by default (G-46 hardening)
    lvSetup();
    $this->travelTo('2026-11-22 09:00:00'); // Sunday (a working day)
    $this->device = AttendanceDevice::factory()->create(['serial_number' => 'SNQ1', 'allowed_ips' => ['203.0.113.10'], 'last_seen_at' => '2026-11-10 08:00:00']);
    $this->employee = Employee::factory()->create(['fingerprint_id' => '101']);
    $this->hr = userWithRoles([Role::Hr]);
});

function qPush(string $body)
{
    return test()->call('POST', '/iclock/cdata?SN=SNQ1&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '203.0.113.10'], $body);
}

it('quarantines device punches older than the correction window or beyond the future skew, applies the rest', function () {
    qPush("101\t2026-11-22 08:00:00\t0\t1\n101\t2026-11-22 09:09:00\t0\t1\n101\t2026-11-22 09:11:00\t0\t1\n101\t2026-11-17 08:00:00\t0\t1\n")->assertOk();

    $byTime = AttendancePunch::query()->get()->keyBy(fn (AttendancePunch $p) => $p->punched_at->setTimezone('Asia/Baghdad')->format('m-d H:i'));
    expect($byTime['11-22 08:00']->quarantined_at)->toBeNull()
        ->and($byTime['11-22 09:09']->quarantined_at)->toBeNull()                         // within 10 minutes
        ->and($byTime['11-22 09:11']->quarantine_reason)->toBe('future')
        ->and($byTime['11-17 08:00']->quarantine_reason)->toBe('backdated')               // 17 Nov + 3 working days < today
        ->and($byTime['11-17 08:00']->quarantine_device_offline_since?->toIso8601String())->toBe('2026-11-10T08:00:00+03:00')
        ->and(AttendancePunch::query()->valid()->count())->toBe(2);
});

it('keeps quarantined unmatched punches out of the unmapped fingerprint list until released', function () {
    qPush("555\t2026-11-01 08:00:00\t0\t1\n")->assertOk();
    Sanctum::actingAs($this->hr);

    $this->getJson('/api/v1/attendance/fingerprints?unmapped=1')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/attendance/quarantined-punches?device_id={$this->device->id}")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_quarantined', true)->assertJsonPath('data.0.quarantine_reason', 'backdated');

    $punch = AttendancePunch::query()->sole();
    $this->postJson("/api/v1/attendance/quarantined-punches/{$punch->id}/release", ['reason' => 'outage'])->assertOk()
        ->assertJsonPath('data.is_quarantined', false);
    $this->getJson('/api/v1/attendance/fingerprints?unmapped=1')->assertOk()->assertJsonCount(1, 'data');
});

it('never lists an HR member\'s own quarantined punches to them; a second release is 422', function () {
    $hrEmployee = Employee::query()->findOrFail($this->hr->employee_id);
    $hrEmployee->update(['fingerprint_id' => '900']);
    qPush("900\t2026-11-01 08:00:00\t0\t1\n101\t2026-11-01 08:00:00\t0\t1\n")->assertOk();
    Sanctum::actingAs($this->hr);

    $listed = $this->getJson('/api/v1/attendance/quarantined-punches')->assertOk()->json('data');
    expect(collect($listed)->pluck('employee_id')->all())->toBe([$this->employee->id]);

    $id = $listed[0]['id'];
    $this->postJson("/api/v1/attendance/quarantined-punches/{$id}/void", ['reason' => 'fake'])->assertOk()->assertJsonPath('data.is_voided', true);
    $this->postJson("/api/v1/attendance/quarantined-punches/{$id}/release", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('punch');
    $this->postJson("/api/v1/attendance/quarantined-punches/{$id}/release", [])->assertUnprocessable();
});

it('narrows a batch release by punch day and validates it', function () {
    qPush("101\t2026-11-01 08:00:00\t0\t1\n101\t2026-11-05 08:00:00\t0\t1\n")->assertOk();
    Sanctum::actingAs($this->hr);

    $r = $this->postJson('/api/v1/attendance/quarantined-punches/release-batch', ['device_id' => $this->device->id, 'reason' => 'outage', 'from' => '2026-11-04', 'to' => '2026-11-06'])->assertOk();
    expect($r->json('data.released'))->toHaveCount(1)->and(AttendancePunch::query()->inQuarantine()->count())->toBe(1);

    $this->postJson('/api/v1/attendance/quarantined-punches/release-batch', ['device_id' => 'nope', 'from' => '2026-11-06', 'to' => '2026-11-01'])
        ->assertUnprocessable()->assertJsonValidationErrors(['device_id', 'reason', 'to']);
});

it('quarantines an HR member\'s own fresh punch through a device they registered or last re-pointed (G-45)', function () {
    $hrEmployee = Employee::query()->findOrFail($this->hr->employee_id);
    $hrEmployee->update(['fingerprint_id' => '900']);
    Sanctum::actingAs($this->hr);
    $deviceId = $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'HOME1', 'name' => 'Home', 'allowed_ips' => ['198.51.100.7']])
        ->assertCreated()->assertJsonPath('data.approval_status', 'pending')->json('data.id');
    // G-46: a second person (here the CEO) approves the new device first.
    $ceo = userWithRoles([Role::Ceo]);
    Sanctum::actingAs($ceo);
    $this->postJson("/api/v1/attendance/devices/{$deviceId}/approve")->assertOk()->assertJsonPath('data.approval_status', 'approved');
    app('auth')->forgetGuards();

    $push = fn (string $body) => $this->call('POST', '/iclock/cdata?SN=HOME1&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.7'], $body);
    $push("900\t2026-11-22 08:30:00\t0\t1\n101\t2026-11-22 08:31:00\t0\t1\n")->assertOk();

    expect(AttendancePunch::query()->where('fingerprint_id', '900')->value('quarantine_reason'))->toBe('own_device')
        ->and(AttendancePunch::query()->where('fingerprint_id', '101')->value('quarantined_at'))->toBeNull(); // someone else's: applied

    // Another HR member re-points the allow-list: from then on THEIR own punches through it are quarantined, not the first one's.
    $other = userWithRoles([Role::Hr]);
    Employee::query()->findOrFail($other->employee_id)->update(['fingerprint_id' => '901']);
    Sanctum::actingAs($other);
    $this->patchJson("/api/v1/attendance/devices/{$deviceId}", ['allowed_ips' => ['198.51.100.8']])->assertOk()->assertJsonPath('data.approval_status', 'pending');
    Sanctum::actingAs($ceo);
    $this->postJson("/api/v1/attendance/devices/{$deviceId}/approve")->assertOk();
    app('auth')->forgetGuards();
    $this->call('POST', '/iclock/cdata?SN=HOME1&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.8'], "901\t2026-11-22 08:40:00\t0\t1\n900\t2026-11-22 08:41:00\t0\t1\n")->assertOk();

    expect(AttendancePunch::query()->where('fingerprint_id', '901')->value('quarantine_reason'))->toBe('own_device')
        ->and(AttendancePunch::query()->where('fingerprint_id', '900')->where('punched_at', '>', '2026-11-22 08:40:00+03')->value('quarantine_reason'))->toBe('own_device'); // still the registrant
});

it('quarantines EVERY punch from a device waiting for approval, and lets no registrant or IP changer approve it (G-46)', function () {
    Sanctum::actingAs($this->hr);
    $deviceId = $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'NEW9', 'name' => 'Branch', 'allowed_ips' => ['198.51.100.9']])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/attendance/devices/{$deviceId}/approve")->assertForbidden();
    app('auth')->forgetGuards();

    $this->call('POST', '/iclock/cdata?SN=NEW9&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.9'], "101\t2026-11-22 08:30:00\t0\t1\n")->assertOk();
    expect(AttendancePunch::query()->where('device_id', $deviceId)->value('quarantine_reason'))->toBe('device_pending');

    Sanctum::actingAs(userWithRoles()); // a plain employee
    $this->postJson("/api/v1/attendance/devices/{$deviceId}/approve")->assertForbidden();
    Sanctum::actingAs(userWithRoles([Role::Hr])); // another HR member
    $this->postJson("/api/v1/attendance/devices/{$deviceId}/approve")->assertOk()->assertJsonPath('data.approval_status', 'approved');
});

it('releases on device approval only the held punches inside the H-16 window; the rest keep their own reason (G-46 c)', function () {
    Sanctum::actingAs($this->hr);
    $deviceId = $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'BUF1', 'name' => 'Branch', 'allowed_ips' => ['198.51.100.10']])->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
    $this->call('POST', '/iclock/cdata?SN=BUF1&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.10'],
        "101\t2026-11-22 08:15:00\t0\t1\n101\t2026-09-23 08:00:00\t0\t1\n101\t2026-11-22 11:00:00\t0\t1\n")->assertOk();

    Sanctum::actingAs(userWithRoles([Role::Hr]));
    $this->postJson("/api/v1/attendance/devices/{$deviceId}/approve")->assertOk();

    $reasons = AttendancePunch::query()->where('device_id', $deviceId)->orderBy('punched_at')->get()
        ->map(fn (AttendancePunch $p): array => [$p->punched_at->setTimezone('Asia/Baghdad')->format('m-d H:i'), $p->isInQuarantine(), $p->quarantine_reason])->all();
    expect($reasons)->toBe([
        ['09-23 08:00', true, 'backdated'],      // 60 days old: an explicit HR review
        ['11-22 08:15', false, 'device_pending'], // inside the window: released by the approval
        ['11-22 11:00', true, 'future'],         // 2 hours ahead at push time
    ]);

    // The registrant still can't release the back-dated one.
    Sanctum::actingAs($this->hr);
    $old = AttendancePunch::query()->where('device_id', $deviceId)->where('quarantine_reason', 'backdated')->sole();
    $this->postJson("/api/v1/attendance/quarantined-punches/{$old->id}/release", ['reason' => 'x'])->assertForbidden();
});

it('names the employee and the device on quarantined rows (B4-3); unmatched punches name nobody', function () {
    $this->device->update(['name' => 'Main gate']);
    $this->employee->update(['full_name_en' => 'Sara Ali', 'full_name_ar' => 'سارة علي']);
    qPush("101\t2026-11-17 08:00:00\t0\t1\n555\t2026-11-17 08:05:00\t0\t1\n")->assertOk();
    Sanctum::actingAs($this->hr);

    $rows = collect($this->getJson('/api/v1/attendance/quarantined-punches')->assertOk()->json('data'))->keyBy('fingerprint_id');

    expect($rows['101']['employee'])->toBe(['id' => $this->employee->id, 'name' => $this->employee->fresh()->translatedName()])
        ->and($rows['101']['device'])->toBe(['id' => $this->device->id, 'name' => 'Main gate'])
        ->and($rows['555']['employee'])->toBeNull()
        ->and($rows['555']['device'])->toBe(['id' => $this->device->id, 'name' => 'Main gate']);
});
