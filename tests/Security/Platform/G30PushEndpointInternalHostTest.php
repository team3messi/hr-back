<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, Low). Target: tests/Security/Platform/. G-30 (Low), the server-request-forgery half:
 * PushSubscriptionRequest accepts any `url:https` endpoint, and SendWebPush later POSTs to it from the server. Any
 * logged-in employee can make the server send requests to internal hosts (loopback, private ranges, the cloud metadata
 * address, intranet names). The body is encrypted, so it is a limited SSRF (port scan / blind POST).
 * SAFE behaviour: POST /push-subscriptions answers 422 (`endpoint`) when the endpoint host is an IP literal, `localhost`,
 * a single-label name or an internal suffix (.local, .internal, .localhost), or carries an explicit port other than 443.
 * Public push-service hosts (fcm.googleapis.com, updates.push.services.mozilla.com, web.push.apple.com,
 * *.notify.windows.com) keep working (guard). ASSUMPTION: a full allow-list of push services is also acceptable as
 * long as those hosts pass; note tests/Feature/Notifications/PushNotificationsTest.php uses https://push.example.test,
 * which a strict allow-list would have to keep (config) or that test would need updating.
 * The other half of G-30 (an endpoint moves to whoever posts it) is proposed as an accepted risk, not tested here.
 * Tagged test FAILS today: every endpoint below is stored (204).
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

function g30Subscribe($test, string $endpoint)
{
    return $test->postJson('/api/v1/push-subscriptions', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']]);
}

it('G-30: a push endpoint on an internal host is refused', function (string $endpoint) {
    $r = g30Subscribe($this, $endpoint);

    expect($r->status())->toBe(422, "G-30: internal endpoint {$endpoint} accepted ({$r->status()})");
    $r->assertJsonValidationErrors('endpoint');
})->with([
    'loopback' => 'https://127.0.0.1/push',
    'private range with port' => 'https://10.0.0.5:8443/admin',
    'metadata address' => 'https://169.254.169.254/latest/meta-data',
    'ipv6 loopback' => 'https://[::1]/push',
    'localhost' => 'https://localhost/push',
    'single-label intranet name' => 'https://intranet/push',
    'internal suffix' => 'https://db.internal/push',
]);

it('G-30 guard: real push-service endpoints are accepted', function (string $endpoint) {
    g30Subscribe($this, $endpoint)->assertNoContent();
})->with([
    'https://fcm.googleapis.com/fcm/send/abc123',
    'https://updates.push.services.mozilla.com/wpush/v2/abc123',
    'https://web.push.apple.com/QGx1abc',
]);
