<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (re-verification bypass of G-05 / G-10). G-45 (Medium, new).
 * Scenario: an HR member (attendance.devices, still an HR default after G-05) registers a "device" with any serial
 * and their HOME address as the single /32 allowed IP (H-16 accepts it: a single address), then POSTs
 * /iclock/cdata?SN=…&table=ATTLOG from home with "<own fingerprint>\t<today 07:55>". The punch is fresh, so it is not
 * quarantined (H-16 only quarantines back-dated / future punches), and it is applied to the HR member's OWN
 * attendance: this bypasses G-10 / H-04 (HR can't record a manual punch for itself).
 * Safe (proposal, needs an owner decision on the exact rule): a punch for an HR member that arrives through a device
 * that the same HR member registered or whose allow-list they last changed is not applied (quarantined for another
 * HR member), or device registration / allow-list changes need a second person.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

it('G-45: an HR member cannot feed their own attendance through a device they registered themselves', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    config(['hr.attendance.device_push_enabled' => true]); // /iclock is off by default (G-04 DEFERRED); these specs document the decided rules
    lvSetup();
    $this->travelTo('2026-11-22 08:00:00');
    $hr = tap(User::factory()->forEmployee(Employee::factory()->create(['fingerprint_id' => '900']))->create())->assignRole(['employee', 'hr']);

    Sanctum::actingAs($hr);
    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'HOME-001', 'name' => 'Branch', 'allowed_ips' => ['198.51.100.7']])->assertCreated();
    app('auth')->forgetGuards();

    $this->call('POST', '/iclock/cdata?SN=HOME-001&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.7'], "900\t2026-11-22 07:55:00\t0\t1\t0\t0\t0\n");

    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));
    $applied = collect($this->getJson("/api/v1/employees/{$hr->employee_id}/attendance/punches?from=2026-11-22&to=2026-11-22")->assertOk()->json('data'))
        ->filter(fn (array $p): bool => ($p['is_quarantined'] ?? false) === false);
    expect($applied)->toBeEmpty('G-45: the HR member\'s own punch from a self-registered device was applied');
});
