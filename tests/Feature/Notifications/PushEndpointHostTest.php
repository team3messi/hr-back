<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

/* G-30, beyond the auditor's spec: short IPv4 spellings and ports. Unsubscribing is never blocked by the host rule. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('employee'));
});

it('refuses short IPv4 forms, internal suffixes and custom ports', function (string $endpoint) {
    $this->postJson('/api/v1/push-subscriptions', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']])
        ->assertUnprocessable()->assertJsonValidationErrors('endpoint');
})->with(['https://127.1/x', 'https://10.0x1/x', 'https://printer.local/x', 'https://fcm.googleapis.com:8443/x', 'https://LOCALHOST./x']);

it('refuses a public name that is not a browser push service (e.g. one resolving to an internal address)', function (string $endpoint) {
    $this->postJson('/api/v1/push-subscriptions', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']])
        ->assertUnprocessable()->assertJsonValidationErrors('endpoint');
})->with([
    'nip.io' => 'https://127.0.0.1.nip.io/push',
    'attacker host' => 'https://push.attacker.example/x',
    'look-alike suffix' => 'https://evilpush.apple.com/x',
    'bare wildcard suffix' => 'https://push.apple.com/x',
    'suffix inside a name' => 'https://fcm.googleapis.com.attacker.example/x',
]);

it('accepts the allowlisted push services, wildcards for subdomains, and a host added by configuration', function () {
    foreach (['https://android.googleapis.com/gcm/send/a', 'https://web.push.apple.com/x', 'https://wns2-db5p.notify.windows.com/w/?token=x'] as $endpoint) {
        $this->postJson('/api/v1/push-subscriptions', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']])->assertNoContent();
    }

    config(['hr.push.allowed_endpoint_hosts' => ['push.example.test']]);
    $this->postJson('/api/v1/push-subscriptions', ['endpoint' => 'https://push.example.test/x', 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']])->assertNoContent();
    $this->postJson('/api/v1/push-subscriptions', ['endpoint' => 'https://fcm.googleapis.com/x', 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']])->assertUnprocessable();
});

it('accepts an explicit :443 and still lets anyone unsubscribe any endpoint', function () {
    $this->postJson('/api/v1/push-subscriptions', ['endpoint' => 'https://fcm.googleapis.com:443/fcm/send/a', 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']])->assertNoContent();
    $this->deleteJson('/api/v1/push-subscriptions', ['endpoint' => 'https://10.0.0.5/x'])->assertNoContent();
});
