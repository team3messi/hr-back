<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;

beforeEach(function () {
    config(['hr.attendance.device_push_enabled' => true]); // /iclock is off by default (G-46 hardening)
    $this->travelTo('2026-11-20 09:00:00');
    $this->device = AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560001', 'allowed_ips' => ['127.0.0.1']]);
});

function devicePost(string $query, string $body, string $ip = '127.0.0.1', string $path = '/iclock/cdata'): TestResponse
{
    return test()->call('POST', $path.'?'.$query, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => $ip], $body);
}

function deviceGet(string $uri, string $ip = '127.0.0.1'): TestResponse
{
    return test()->call('GET', $uri, [], [], [], ['REMOTE_ADDR' => $ip]);
}

it('answers the handshake with the ADMS options in plain text and records the contact', function () {
    $response = deviceGet('/iclock/cdata?SN=CQZ7231560001&options=all&pushver=2.4.1&language=69')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

    $lines = explode("\r\n", trim($response->getContent() ?: ''));
    expect($lines[0])->toBe('GET OPTION FROM: CQZ7231560001')
        ->and($lines)->toContain('ATTLOGStamp=None', 'TransFlag=TransData AttLog', 'Realtime=1', 'TransInterval=1', 'TimeZone=3')
        ->and($this->device->fresh()?->last_seen_at?->toDateTimeString())->toBe('2026-11-20 09:00:00');
});

it('stores ATTLOG punches (Baghdad time, matched or unmatched) and replies OK with the count', function () {
    Event::fake([PunchesRecorded::class]);
    $employee = Employee::factory()->create(['fingerprint_id' => '101']);
    $body = "101\t2026-11-20 07:58:12\t0\t1\t0\t0\t0\n999\t2026-11-20 08:01:00\t0\t1\t0\t0\t0\n";

    devicePost('SN=CQZ7231560001&table=ATTLOG&Stamp=9999', $body)->assertOk()->assertSeeText('OK: 2');

    $matched = AttendancePunch::query()->where('fingerprint_id', '101')->sole();
    $unmatched = AttendancePunch::query()->where('fingerprint_id', '999')->sole();

    expect($matched->employee_id)->toBe($employee->id)
        ->and($matched->punched_at->utc()->toDateTimeString())->toBe('2026-11-20 04:58:12')
        ->and($matched->source->value)->toBe('device')
        ->and($matched->device_id)->toBe($this->device->id)
        ->and($matched->raw)->toMatchArray(['status' => '0', 'verify' => '1'])
        ->and($unmatched->employee_id)->toBeNull();

    Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-20']);
});

it('ignores a resend of the same records (device retry) but still acknowledges them', function () {
    $body = "101\t2026-11-20 07:58:12\t0\t1\n";

    devicePost('SN=CQZ7231560001&table=ATTLOG', $body)->assertSeeText('OK: 1');
    devicePost('SN=CQZ7231560001&table=ATTLOG', $body)->assertSeeText('OK: 1');

    expect(AttendancePunch::query()->count())->toBe(1);
});

it('skips and logs malformed lines', function () {
    Log::spy();

    devicePost('SN=CQZ7231560001&table=ATTLOG', "101\t2026-11-20 07:58:12\t0\t1\n\t2026-11-20 08:00:00\n102\t2026-02-31 08:00:00\n103\tyesterday\n\r\n")
        ->assertSeeText('OK: 1');

    expect(AttendancePunch::query()->count())->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'malformed') && $context['count'] === 3);
});

it('acknowledges and ignores other tables', function (string $table) {
    devicePost("SN=CQZ7231560001&table={$table}", "OPLOG 4\t0\t2026-11-20 08:00:00\t0\t0\t0\t0\n")->assertOk()->assertSeeText('OK');

    expect(AttendancePunch::query()->count())->toBe(0);
})->with(['OPERLOG', 'ATTPHOTO', 'USERINFO']);

it('answers the command poll and command results with OK', function () {
    deviceGet('/iclock/getrequest?SN=CQZ7231560001')->assertOk()->assertSeeText('OK');
    test()->call('POST', '/iclock/devicecmd?SN=CQZ7231560001', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'ID=1&Return=0&CMD=INFO')->assertOk()->assertSeeText('OK');
});

it('accepts the legacy .aspx paths', function () {
    deviceGet('/iclock/cdata.aspx?SN=CQZ7231560001&options=all')->assertOk()->assertSeeText('GET OPTION FROM: CQZ7231560001');
});

it('rejects unknown, inactive and missing serial numbers, and devices without an allow-list, with a generic 403 and a logged reason', function (string $uri, string $reason) {
    Log::spy();
    AttendanceDevice::factory()->create(['serial_number' => 'OFF0001', 'is_active' => false, 'allowed_ips' => ['127.0.0.1']]);
    AttendanceDevice::factory()->create(['serial_number' => 'OPEN0001', 'allowed_ips' => null]);

    deviceGet($uri)->assertForbidden()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertContent('ERROR');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $log) => $log === 'Attendance device push rejected: '.$reason || str_starts_with($log, 'Attendance device push rejected: '.$reason));
})->with([
    'unknown' => ['/iclock/cdata?SN=NOPE123&options=all', 'unknown serial number'],
    'inactive' => ['/iclock/cdata?SN=OFF0001&options=all', 'inactive device'],
    'missing' => ['/iclock/cdata?options=all', 'missing serial number'],
    'no allow-list' => ['/iclock/cdata?SN=OPEN0001&options=all', 'the device has no IP allow-list'],
]);

it('answers an unknown serial and a wrong IP with exactly the same body', function () {
    $unknown = deviceGet('/iclock/cdata?SN=NOPE123&options=all')->assertForbidden();
    $wrongIp = deviceGet('/iclock/cdata?SN=CQZ7231560001&options=all', '192.0.2.1')->assertForbidden();

    expect($unknown->getContent())->toBe('ERROR')->and($wrongIp->getContent())->toBe($unknown->getContent());
});

it('rejects the command poll and command results of a rejected device', function () {
    deviceGet('/iclock/getrequest?SN=NOPE123')->assertForbidden()->assertContent('ERROR');
    devicePost('SN=NOPE123', 'ID=1&Return=0', path: '/iclock/devicecmd')->assertForbidden()->assertContent('ERROR');
    deviceGet('/iclock/getrequest?SN=CQZ7231560001', '192.0.2.1')->assertForbidden();
});

it('accepts a serial number with surrounding spaces', function () {
    deviceGet('/iclock/cdata?SN=%20CQZ7231560001%20&options=all')->assertOk()->assertSeeText('GET OPTION FROM: CQZ7231560001');
});

it('truncates and cleans what it logs about rejected requests', function () {
    Log::spy();

    deviceGet('/iclock/cdata?SN='.rawurlencode(str_repeat('A', 500)."\x00\xff").'&table='.rawurlencode("x\x01y"))->assertForbidden();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $log, array $context) => mb_strlen((string) $context['serial_number']) === 200
        && mb_check_encoding((string) $context['serial_number'], 'UTF-8')
        && $context['table'] === 'x?y');
});

it('stores nothing from a rejected device', function () {
    devicePost('SN=NOPE123&table=ATTLOG', "101\t2026-11-20 07:58:12\t0\t1\n")->assertForbidden();

    expect(AttendancePunch::query()->count())->toBe(0);
});

it('enforces the IP allow-list: exact single addresses only; a stored range trusts nobody (G-04)', function () {
    $this->device->update(['allowed_ips' => ['203.0.113.0/24', '198.51.100.7']]);

    deviceGet('/iclock/getrequest?SN=CQZ7231560001', '192.0.2.1')->assertForbidden()->assertContent('ERROR');
    devicePost('SN=CQZ7231560001&table=ATTLOG', "101\t2026-11-20 07:58:12\t0\t1\n", '192.0.2.1')->assertForbidden();
    expect(AttendancePunch::query()->count())->toBe(0)->and($this->device->fresh()?->last_seen_at)->toBeNull();

    deviceGet('/iclock/getrequest?SN=CQZ7231560001', '203.0.113.45')->assertForbidden(); // inside the legacy /24
    deviceGet('/iclock/getrequest?SN=CQZ7231560001', '198.51.100.7')->assertOk();
});

it('handles IPv6 addresses, IPv6 ranges and IPv4-mapped IPv6', function (array $allowList, string $ip, bool $allowed) {
    $this->device->update(['allowed_ips' => $allowList]);

    $response = deviceGet('/iclock/getrequest?SN=CQZ7231560001', $ip);
    $allowed ? $response->assertOk() : $response->assertForbidden();
})->with([
    'ipv6 address' => [['2001:db8::10'], '2001:db8::10', true],
    'ipv6 other address' => [['2001:db8::10'], '2001:db8::11', false],
    'ipv6 /48 (a range, never trusted)' => [['2001:db8:1::/48'], '2001:db8:1:ffff::1', false],
    'ipv6 /128' => [['2001:db8:1::5/128'], '2001:db8:1::5', true],
    'ipv6 written differently' => [['2001:0db8:0000::0010'], '2001:db8::10', true],
    'outside ipv6 /48' => [['2001:db8:1::/48'], '2001:db8:2::1', false],
    'mapped client, ipv4 entry' => [['203.0.113.10'], '::ffff:203.0.113.10', true],
    'ipv4 client, mapped entry' => [['::ffff:203.0.113.10'], '203.0.113.10', true],
    'ipv4 client, mapped /120 (a range)' => [['::ffff:203.0.113.0/120'], '203.0.113.77', false],
    'ipv4 client outside mapped /120' => [['::ffff:203.0.113.0/120'], '203.0.114.1', false],
]);

it('ignores X-Forwarded-For from an untrusted peer', function () {
    $this->device->update(['allowed_ips' => ['203.0.113.10']]);

    test()->call('GET', '/iclock/getrequest?SN=CQZ7231560001', [], [], [], [
        'REMOTE_ADDR' => '192.0.2.1',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
    ])->assertForbidden();
});

it('lives outside /api/v1 and needs no token', function () {
    $this->getJson('/api/v1/iclock/cdata?SN=CQZ7231560001')->assertNotFound();
    deviceGet('/iclock/cdata?SN=CQZ7231560001')->assertOk();
});

it('skips lines with invalid UTF-8 or control bytes but stores the valid ones', function () {
    Log::spy();
    $body = "101\t2026-11-20 07:58:12\t0\t1\n"
        ."102\t2026-11-20 08:00:00\t0\t1\xff\xfe\n"
        ."10\x003\t2026-11-20 08:01:00\t0\t1\n"
        ."104\t2026-11-20 08:02:00\x07\t0\t1\n"
        ."105\t2026-11-20 08:03:00\t0\t1\n";

    devicePost('SN=CQZ7231560001&table=ATTLOG', $body)->assertOk()->assertContent('OK: 2');

    expect(AttendancePunch::query()->pluck('fingerprint_id')->sort()->values()->all())->toBe(['101', '105']);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'malformed')
        && $context['count'] === 3
        && collect($context['lines'])->every(fn (?string $line) => $line !== null && mb_check_encoding($line, 'UTF-8') && ! str_contains($line, "\x00")));
});

it('drops times older than 2 years; quarantines (never drops) the far future and the back-dated (G-04)', function () {
    $body = "101\t2026-11-20 09:10:00\t0\t1\n"   // now + 10 min: within the clock skew, applied
        ."102\t2026-11-20 09:10:01\t0\t1\n"      // beyond the skew: quarantined (future)
        ."103\t2024-11-20 09:00:00\t0\t1\n"      // exactly 2 years: stored, but quarantined (back-dated)
        ."104\t2024-11-20 08:59:59\t0\t1\n";     // older than 2 years: invalid

    devicePost('SN=CQZ7231560001&table=ATTLOG', $body)->assertContent('OK: 3');

    expect(AttendancePunch::query()->pluck('fingerprint_id')->sort()->values()->all())->toBe(['101', '102', '103'])
        ->and(AttendancePunch::query()->inQuarantine()->pluck('quarantine_reason', 'fingerprint_id')->all())->toEqual(['102' => 'future', '103' => 'backdated']);
});

it('handles at most 5000 lines per push and acknowledges only those (the device resends the rest)', function () {
    $lines = [];
    foreach (range(0, 5002) as $i) {
        $lines[] = sprintf("%d\t2026-11-%02d %02d:%02d:%02d\t0\t1", 1000 + $i % 50, 1 + intdiv($i, 3600) % 19, intdiv($i, 60) % 24, $i % 60, $i % 60);
    }

    devicePost('SN=CQZ7231560001&table=ATTLOG', implode("\n", $lines))->assertContent('OK: 5000');

    expect(AttendancePunch::query()->count())->toBe(5000);
});
