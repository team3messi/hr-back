<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-22). Asserts the SAFE behaviour: FAILS while the bypass works.
 *
 * Scenario (the one the G-22 finding names: "an account HR already controls, HR set its password"): a brand-new account has never
 * logged in, so HR legitimately gets its readable temporary password (POST /users/{id}/temporary-password, H-01).
 * Before the holder signs in, the CEO grants it hr (PUT /users/{id}/roles). HR then logs in with the temporary password
 * it holds, changes it, and owns a second hr account.
 *
 * Why the fix misses it: Identity/Actions/SyncUserRoles.php:73-77 (and Console/GrantRoleCommand.php:69) only revoke
 * tokens / refresh tokens / sessions. A session is not the only credential: the password HR knows still works. The safe
 * behaviour in docs/SECURITY.md (finding ids) (G-22) is "revokes tokens and sessions AND sends a reset link", i.e. the
 * credential itself is rotated (unknown random password + link to the holder's own address).
 * Safe: after the sensitive grant the previously known password no longer logs in.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('G-22 bypass: a password known before a sensitive grant does not log in afterwards', function () {
    $employee = Employee::factory()->inDepartment($this->w->ops)->create();
    $target = tap(User::factory()->forEmployee($employee)->mustChangePassword()->create())->assignRole('employee')->refresh();

    Sanctum::actingAs($this->w->hr);
    $known = $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertOk()->json('data.temporary_password');
    expect($known)->toBeString('setup: the brand-new account did not get a readable temporary password');

    Sanctum::actingAs($this->w->ceo);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();

    app('auth')->forgetGuards();
    $status = $this->postJson('/api/v1/auth/login', ['login' => $target->email, 'password' => $known])->status();

    expect($status)->not->toBe(200, 'G-22: HR logged into the newly granted hr account with the password it already knew');
});
