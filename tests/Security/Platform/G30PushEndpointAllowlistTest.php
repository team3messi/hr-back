<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (lead decision, 2026-11-22). Target: tests/Security/Platform/. G-30 residual.
 * The host check was syntactic: a public DNS name that resolves to an internal address (127.0.0.1.nip.io), or any
 * attacker host, was stored and later POSTed to by the server. Lead: push endpoints must match an ALLOWLIST of the
 * browser push-service hosts (exact host or a listed parent domain on a label boundary).
 * SAFE: every endpoint below → 422 on `endpoint`; the real push services stay accepted (guard).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->seed(RolesAndPermissionsSeeder::class);
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('employee'));
});

function g30aSubscribe($test, string $endpoint)
{
    return $test->postJson('/api/v1/push-subscriptions', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']]);
}

it('G-30 allowlist: an endpoint outside the push-service allowlist is refused', function (string $endpoint) {
    $r = g30aSubscribe($this, $endpoint);
    expect($r->status())->toBe(422, "G-30: {$endpoint} accepted ({$r->status()})");
    $r->assertJsonValidationErrors('endpoint');
})->with([
    'public name resolving to loopback' => 'https://127.0.0.1.nip.io/push',
    'attacker host' => 'https://push.attacker.example/x',
    'allowlisted name as a prefix' => 'https://fcm.googleapis.com.evil.test/fcm/send/abc',
    'allowlisted name without a label boundary' => 'https://evilfcm.googleapis.com.evil.test/x',
    'look-alike suffix' => 'https://notgoogleapis.com/fcm/send/abc',
    'userinfo trick' => 'https://fcm.googleapis.com@evil.test/fcm/send/abc',
]);

it('G-30 allowlist guard: the browser push services are accepted', function (string $endpoint) {
    expect(g30aSubscribe($this, $endpoint)->status())->toBeIn([200, 201, 204]);
})->with([
    'https://fcm.googleapis.com/fcm/send/abc123',
    'https://updates.push.services.mozilla.com/wpush/v2/abc123',
    'https://web.push.apple.com/QGx1abc',
]);
