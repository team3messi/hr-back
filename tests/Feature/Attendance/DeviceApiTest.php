<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

function deviceUser(string $role): User
{
    $user = tap($role === 'system_admin' ? User::factory()->create() : User::factory()->forEmployee()->create())->assignRole(array_unique([$role, ...($role === 'system_admin' ? [] : ['employee'])]));
    Sanctum::actingAs($user);

    return $user;
}

it('registers a device (audited) for HR only (security audit G-05: not the system admin)', function () {
    deviceUser('hr');

    $this->postJson('/api/v1/attendance/devices', [
        'serial_number' => 'CQZ7231560001', 'name' => 'Main entrance', 'location' => 'Ground floor',
        'allowed_ips' => ['203.0.113.10', '2001:db8:1::10'],
    ])->assertCreated()
        ->assertJsonPath('data.serial_number', 'CQZ7231560001')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.allowed_ips', ['203.0.113.10', '2001:db8:1::10'])
        ->assertJsonPath('data.last_seen_at', null);

    expect(AuditLog::query()->where('action', AuditAction::Created)->where('subject_type', AttendanceDevice::class)->exists())->toBeTrue();

    deviceUser('system_admin');
    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'X2', 'name' => 'X', 'allowed_ips' => ['203.0.113.11']])->assertForbidden();
});

it('lists and shows devices, filtered by active state', function () {
    deviceUser('hr');
    $on = AttendanceDevice::factory()->create(['name' => 'A']);
    AttendanceDevice::factory()->create(['name' => 'B', 'is_active' => false]);

    $this->getJson('/api/v1/attendance/devices')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.name', 'A');
    $this->getJson('/api/v1/attendance/devices?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'B');
    $this->getJson("/api/v1/attendance/devices/{$on->id}")->assertOk()->assertJsonPath('data.id', $on->id);
});

it('updates name, location, allowed IPs and deactivates; never changes the serial number', function () {
    deviceUser('hr');
    $device = AttendanceDevice::factory()->create(['serial_number' => 'SN1', 'allowed_ips' => ['203.0.113.10']]);

    $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['name' => 'Back door', 'allowed_ips' => ['198.51.100.7'], 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.name', 'Back door')
        ->assertJsonPath('data.allowed_ips', ['198.51.100.7'])
        ->assertJsonPath('data.is_active', false);

    $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['allowed_ips' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_ips');

    $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['serial_number' => 'SN2'])
        ->assertUnprocessable()->assertJsonValidationErrors('serial_number');

    expect($device->fresh()?->serial_number)->toBe('SN1');
});

it('validates the device', function (array $body, string $error) {
    deviceUser('hr');
    AttendanceDevice::factory()->create(['serial_number' => 'TAKEN1']);

    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'NEW1', 'name' => 'X', 'allowed_ips' => ['203.0.113.10'], ...$body])
        ->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'duplicate serial' => [['serial_number' => 'TAKEN1'], 'serial_number'],
    'serial with spaces' => [['serial_number' => 'A B'], 'serial_number'],
    'missing name' => [['name' => null], 'name'],
    'bad IP' => [['allowed_ips' => ['300.1.1.1']], 'allowed_ips.0'],
    'bad CIDR bits' => [['allowed_ips' => ['203.0.113.0/33']], 'allowed_ips.0'],
    'hostname' => [['allowed_ips' => ['office.example.com']], 'allowed_ips.0'],
    'duplicate IP' => [['allowed_ips' => ['203.0.113.10', '203.0.113.10']], 'allowed_ips.0'],
    'no allow-list' => [['allowed_ips' => null], 'allowed_ips'],
    'empty allow-list' => [['allowed_ips' => []], 'allowed_ips'],
    'any address /0' => [['allowed_ips' => ['0.0.0.0/0']], 'allowed_ips.0'],
    'ipv4 wider than /24' => [['allowed_ips' => ['203.0.112.0/23']], 'allowed_ips.0'],
    'ipv6 /0' => [['allowed_ips' => ['::/0']], 'allowed_ips.0'],
    'ipv6 wider than /48' => [['allowed_ips' => ['2001:db8::/32']], 'allowed_ips.0'],
    'mapped ipv4 wider than /24' => [['allowed_ips' => ['::ffff:203.0.112.0/119']], 'allowed_ips.0'],
]);

it('requires an allow-list on create and when changing a device that has none', function () {
    deviceUser('hr');
    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'NEW1', 'name' => 'X'])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_ips');

    $legacy = AttendanceDevice::factory()->create(['allowed_ips' => null]);
    $this->patchJson("/api/v1/attendance/devices/{$legacy->id}", ['name' => 'Renamed'])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_ips');
    $this->patchJson("/api/v1/attendance/devices/{$legacy->id}", ['name' => 'Renamed', 'allowed_ips' => ['203.0.113.10']])->assertOk();
});

it('accepts single addresses only (security audit G-04: one /32 per device)', function (string $entry) {
    deviceUser('hr');

    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'NEW1', 'name' => 'X', 'allowed_ips' => [$entry]])->assertCreated();
})->with(['203.0.113.10', '203.0.113.10/32', '2001:db8::10', '2001:db8::10/128', '::ffff:203.0.113.10']);

it('refuses any range, however narrow', function (string $entry) {
    deviceUser('hr');

    $this->postJson('/api/v1/attendance/devices', ['serial_number' => 'NEW1', 'name' => 'X', 'allowed_ips' => [$entry]])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_ips.0');
})->with(['203.0.113.0/24', '203.0.113.8/31', '2001:db8:1::/48', '2001:db8::/127', '::ffff:203.0.113.0/120']);

it('is forbidden without attendance.devices, before validation', function (string $role) {
    deviceUser($role);
    $device = AttendanceDevice::factory()->create();

    // Owner, 2026-11-22: the CEO lists only the pending devices waiting for their approval (none here: approved).
    $role === 'ceo'
        ? $this->getJson('/api/v1/attendance/devices')->assertOk()->assertJsonCount(0, 'data')
        : $this->getJson('/api/v1/attendance/devices')->assertForbidden();
    $this->getJson("/api/v1/attendance/devices/{$device->id}")->assertForbidden();
    $this->postJson('/api/v1/attendance/devices', [])->assertForbidden();
    $this->patchJson("/api/v1/attendance/devices/{$device->id}", ['allowed_ips' => ['nope']])->assertForbidden();
})->with(['employee', 'ceo', 'storekeeper']);

it('requires authentication', function () {
    $this->getJson('/api/v1/attendance/devices')->assertUnauthorized();
    $this->postJson('/api/v1/attendance/devices', [])->assertUnauthorized();
});

it('returns 404 for an unknown device', function () {
    deviceUser('hr');

    $this->getJson('/api/v1/attendance/devices/019a0000-0000-7000-8000-000000000000')->assertNotFound();
});
