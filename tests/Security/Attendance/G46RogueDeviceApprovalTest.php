<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). G-46 ROGUE DEVICE (owner rule; G-45 covers only self-punching). Scenario: an HR member
 * registers a device (or changes an existing device's allowed IP) to an address they control and pushes punches for a
 * COLLEAGUE: forged attendance with no second person involved. Owner rule: a new device, or ANY allowed-IP change, stays
 * INACTIVE until a SECOND person approves it (the CEO, the Deputy, or another HR member; never the person who made the
 * change); until then EVERY punch from it is QUARANTINED (not refused); the CEO and the Deputy are NOTIFIED of every
 * device registration and allowed-IP change. Written from SECURITY_AUDIT.md only.
 *
 * CONTRACT fixed here:
 *   POST /api/v1/attendance/devices/{device}/approve  → 200 (approver ≠ the person who registered it / made the last
 *        allowed-IP change; CEO, Deputy or another HR member), 403 otherwise; audited (an audit row names the device).
 *   Device resource: data.approval_status = "pending" | "approved"; a PATCH of allowed_ips sets it back to "pending".
 *   While pending: /iclock pushes answer OK but every punch is stored quarantined (not applied).
 *   Push routes need the config flag hr.attendance.device_push_enabled (see IclockDisabledByDefaultTest).
 * NOTE for the lead: AttendanceDevice::factory() must keep creating APPROVED devices by default (other specs push
 * through factory devices); add a pending state for tests that need one.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Shared\Models\AuditLog;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    config(['hr.attendance.device_push_enabled' => true]);
    $this->travelTo('2026-11-22 08:00:00');
    $this->w = CoreWorld::build(); // hr and admin hold hr; ceo; deputy
    $this->w->colleague->employee->update(['fingerprint_id' => '101']);
});

function g46Push(string $serial, string $ip, string $line)
{
    return test()->call('POST', "/iclock/cdata?SN={$serial}&table=ATTLOG", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => $ip], $line."\n");
}

function g46Register($test, $hr, string $serial = 'ROGUE-1', string $ip = '198.51.100.7'): AttendanceDevice
{
    Sanctum::actingAs($hr);
    $test->postJson('/api/v1/attendance/devices', ['serial_number' => $serial, 'name' => 'Branch', 'allowed_ips' => [$ip]])->assertCreated();
    app('auth')->forgetGuards();

    return AttendanceDevice::query()->where('serial_number', $serial)->firstOrFail();
}

function g46Applied(): int
{
    return AttendancePunch::query()->where('fingerprint_id', '101')->whereNull('quarantined_at')->count();
}

it('G-46: punches from a newly registered device are quarantined until a second person approves it', function () {
    $device = g46Register($this, $this->w->hr);

    g46Push('ROGUE-1', '198.51.100.7', "101\t2026-11-22 07:55:00\t0\t1\t0\t0\t0")->assertOk();
    expect(g46Applied())->toBe(0, 'G-46: a punch from an unapproved device was applied')
        ->and(AttendancePunch::query()->where('fingerprint_id', '101')->whereNotNull('quarantined_at')->count())->toBe(1);

    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/attendance/devices/{$device->id}/approve")->assertForbidden(); // never self-approved
    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/attendance/devices/{$device->id}/approve")->assertOk();
    app('auth')->forgetGuards();

    // Setup fix (slave2 report): the noon punch must not lie in the future, or H-16 quarantines it as 'future'.
    $this->travelTo('2026-11-22 12:05:00');
    g46Push('ROGUE-1', '198.51.100.7', "101\t2026-11-22 12:00:00\t0\t1\t0\t0\t0")->assertOk();
    expect(g46Applied())->toBe(1);
});

it('G-46: an allowed-IP change puts the device back to pending; the changer cannot approve it, another person can', function () {
    $device = g46Register($this, $this->w->hr);
    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/attendance/devices/{$device->id}/approve")->assertOk();

    Sanctum::actingAs($this->w->admin);
    $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['allowed_ips' => ['203.0.113.99']])->assertOk()->assertJsonPath('data.approval_status', 'pending');
    app('auth')->forgetGuards();

    g46Push('ROGUE-1', '203.0.113.99', "101\t2026-11-22 07:58:00\t0\t1\t0\t0\t0")->assertOk();
    expect(g46Applied())->toBe(0, 'G-46: a punch through a re-pointed, unapproved device was applied');

    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/attendance/devices/{$device->id}/approve")->assertForbidden();
    Sanctum::actingAs($this->w->ceo); // the CEO (or the Deputy, or another HR member) may approve
    $this->postJson("/api/v1/attendance/devices/{$device->id}/approve")->assertOk();
});

it('G-46: the CEO and the Deputy are notified of every registration and allowed-IP change, and approvals are audited', function () {
    $count = fn ($user): int => DB::table('notifications')->where('notifiable_id', $user->id)->count();
    [$ceo0, $dep0] = [$count($this->w->ceo), $count($this->w->deputy)];

    $device = g46Register($this, $this->w->hr);
    expect($count($this->w->ceo))->toBeGreaterThan($ceo0, 'G-46: the CEO was not notified of the registration')
        ->and($count($this->w->deputy))->toBeGreaterThan($dep0, 'G-46: the Deputy was not notified of the registration');

    [$ceo1, $dep1] = [$count($this->w->ceo), $count($this->w->deputy)];
    Sanctum::actingAs($this->w->hr);
    $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['allowed_ips' => ['203.0.113.98']])->assertOk();
    expect($count($this->w->ceo))->toBeGreaterThan($ceo1, 'G-46: the CEO was not notified of the allowed-IP change')
        ->and($count($this->w->deputy))->toBeGreaterThan($dep1, 'G-46: the Deputy was not notified of the allowed-IP change');

    $before = AuditLog::query()->pluck('id')->all();
    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/attendance/devices/{$device->id}/approve")->assertOk();
    expect(AuditLog::query()->whereNotIn('id', $before)->get()->contains(fn (AuditLog $row): bool => $row->subject_id === $device->id || str_contains(json_encode($row->meta) ?: '', $device->id)))
        ->toBeTrue('G-46: the approval was not audited');
});
