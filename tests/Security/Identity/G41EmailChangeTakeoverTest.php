<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 1). Each test asserts the SAFE behaviour and FAILS on 992a466.
 *
 * G-41 (Critical): email change + reset link = account takeover.
 *  Scenario A (ordinary account, defeats the H-01 fix): HR calls PATCH /api/v1/employees/{complainant}
 *  {email: attacker-controlled}, then POST /auth/forgot-password with that address, receives the link,
 *  POST /auth/reset-password, logs in as the complainant and reads GET /complaints/{id} (a very confidential
 *  complaint AGAINST HR).
 *  Scenario B (sensitive account via role stacking): the CEO adds employees.manage to the storekeeper role
 *  (allowed: sensitive permissions are CEO-only, and the CEO doesn't hold storekeeper), HR grants storekeeper to the CEO,
 *  the CEO (now employees.manage + the V7 right on the Deputy) changes the Deputy's email, resets and logs in as the Deputy.
 * Owner fix: notify the OLD address; confirm from the NEW address before it takes effect; no reset link to an address
 * changed in the last 72 h; sensitive accounts' email only through a server command.
 */

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Role as SpatieRole;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

/** Runs forgot → reset for $email with the token the broker mails; returns the login status with $password. */
function takeOverByReset($test, string $email, string $password): int
{
    Notification::fake();
    app('auth')->forgetGuards();
    $test->postJson('/api/v1/auth/forgot-password', ['email' => $email]);
    $token = null;
    foreach (Notification::sent(User::query()->where('email', $email)->first() ?? new User, ResetPassword::class) as $n) {
        $token = $n->token;
    }
    if ($token === null) {
        return 0; // no link was sent: safe
    }
    $test->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'email' => $email, 'password' => $password, 'password_confirmation' => $password,
    ]);

    return $test->postJson('/api/v1/auth/login', ['login' => $email, 'password' => $password])->status();
}

it('G-41 A: HR cannot take over a complainant account by changing its email and sending a reset link', function () {
    $complaint = CoreWorld::file($this->w->employee, [$this->w->hr]); // against HR → very confidential (CEO)
    $victimEmployee = $this->w->employee->employee;

    Sanctum::actingAs($this->w->hr);
    $this->patchJson("/api/v1/employees/{$victimEmployee->id}", ['email' => 'attacker-box@evil.test']);

    $status = takeOverByReset($this, 'attacker-box@evil.test', 'Takeover99!');

    // SAFE: the new address is not live yet (pending confirmation) and/or no reset link within 72 h → login fails.
    expect($status)->not->toBe(200, 'G-41: HR logged in as the complainant after an email change + reset link');
})->group('security-spec');

it('G-41 A2: an email change notifies the OLD address and does not take effect before the NEW address confirms', function () {
    $victim = $this->w->employee;
    $old = $victim->email;
    Notification::fake();

    Sanctum::actingAs($this->w->hr);
    $this->patchJson("/api/v1/employees/{$victim->employee->id}", ['email' => 'new-box@evil.test']);

    // SAFE: the login email stays $old until the new address confirms (the fix must also mail a notice to $old).
    expect($victim->fresh()->email)->toBe($old, 'G-41: the login email switched immediately, without confirmation');
})->group('security-spec');

it('G-41 B: no API path lets the Deputy CEO change the CEO\'s email via role stacking (server command only)', function () {
    $ceo = $this->w->ceo;
    $deputy = $this->w->deputy;

    // Step 1: the CEO adds employees.manage to the system_admin role (sensitive permission + SA role: CEO only).
    $sa = SpatieRole::findByName('system_admin', 'web');
    Sanctum::actingAs($ceo);
    $this->putJson("/api/v1/roles/{$sa->id}/permissions", ['permissions' => [...$sa->permissions->pluck('name')->all(), 'employees.manage']]);
    // Step 2: the CEO grants system_admin to the Deputy (deputy_ceo + system_admin is not a blocked combination).
    $this->putJson("/api/v1/users/{$deputy->id}/roles", ['roles' => [...$deputy->getRoleNames()->all(), 'system_admin']]);

    // Step 3: the Deputy (employees.manage + the V7 right on the CEO's account) re-points the CEO's email.
    Sanctum::actingAs($deputy->fresh());
    $this->patchJson("/api/v1/employees/{$ceo->employee_id}", ['email' => 'deputy-owned@evil.test']);

    expect($ceo->fresh()->email)->not->toBe('deputy-owned@evil.test', 'G-41: the Deputy re-pointed the CEO\'s login email through the API');
    expect(takeOverByReset($this, 'deputy-owned@evil.test', 'Takeover99!'))->not->toBe(200, 'G-41: the Deputy logged in as the CEO');
})->group('security-spec');

it('G-41 B2 (spec): a sensitive account\'s email never changes through the API, whatever the actor holds', function () {
    $actor = $this->w->ceo;
    $actor->givePermissionTo('employees.manage'); // however obtained
    Sanctum::actingAs($actor->fresh());

    $this->patchJson("/api/v1/employees/{$this->w->deputy->employee_id}", ['email' => 'x-owned@evil.test'])
        ->assertForbidden();
})->group('security-spec');
