<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: /ICLOCK DISABLED BY DEFAULT (owner): the fingerprint connection method is decided at
 * the end, before go-live (G-04 DEFERRED). Until then the ZKTeco push endpoints are off by default.
 * CONTRACT: config('hr.attendance.device_push_enabled') ← env HR_DEVICE_PUSH_ENABLED, default false; read per request
 * (so it can be toggled at runtime); off → every /iclock route answers 404 (no device lookup, no punch stored);
 * on → the current behaviour. Written from docs/security/audit-2026-11.md only.
 */

use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 08:00:00');
    AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560001', 'allowed_ips' => ['127.0.0.1']]);
    Employee::factory()->create(['fingerprint_id' => '101']);
});

it('device push is disabled by default (config default false, independent of the test environment)', function () {
    $saved = [$_ENV['HR_DEVICE_PUSH_ENABLED'] ?? null, $_SERVER['HR_DEVICE_PUSH_ENABLED'] ?? null, getenv('HR_DEVICE_PUSH_ENABLED')];
    unset($_ENV['HR_DEVICE_PUSH_ENABLED'], $_SERVER['HR_DEVICE_PUSH_ENABLED']);
    putenv('HR_DEVICE_PUSH_ENABLED');
    try {
        $hr = require config_path('hr.php');
    } finally {
        if ($saved[0] !== null) {
            $_ENV['HR_DEVICE_PUSH_ENABLED'] = $saved[0];
        }
        if ($saved[1] !== null) {
            $_SERVER['HR_DEVICE_PUSH_ENABLED'] = $saved[1];
        }
        if ($saved[2] !== false) {
            putenv('HR_DEVICE_PUSH_ENABLED='.$saved[2]);
        }
    }

    expect($hr['attendance']['device_push_enabled'] ?? null)->toBeFalse();
});

it('with the flag off, every /iclock route answers 404 and stores nothing', function () {
    config(['hr.attendance.device_push_enabled' => false]);
    $server = ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '127.0.0.1'];

    foreach ([['GET', '/iclock/cdata?SN=CQZ7231560001&options=all'], ['GET', '/iclock/cdata.aspx?SN=CQZ7231560001'],
        ['POST', '/iclock/cdata?SN=CQZ7231560001&table=ATTLOG'], ['POST', '/iclock/cdata.aspx?SN=CQZ7231560001&table=ATTLOG'],
        ['GET', '/iclock/getrequest?SN=CQZ7231560001'], ['GET', '/iclock/getrequest.aspx?SN=CQZ7231560001'],
        ['POST', '/iclock/devicecmd?SN=CQZ7231560001'], ['POST', '/iclock/devicecmd.aspx?SN=CQZ7231560001']] as [$method, $uri]) {
        expect($this->call($method, $uri, [], [], [], $server, "101\t2026-11-22 07:55:00\t0\t1\t0\t0\t0\n")->status())->toBe(404, "{$method} {$uri}");
    }
    expect(AttendancePunch::query()->count())->toBe(0);
});

it('with the flag on, the push works as before', function () {
    config(['hr.attendance.device_push_enabled' => true]);

    $this->call('POST', '/iclock/cdata?SN=CQZ7231560001&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '127.0.0.1'], "101\t2026-11-22 07:55:00\t0\t1\t0\t0\t0\n")
        ->assertOk()->assertSeeText('OK: 1');
});
