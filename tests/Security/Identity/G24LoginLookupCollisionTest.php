<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, Low). Target: tests/Security/Identity/. G-24 (Low): Login::findUser() matches
 * `lower(email) = ?` OR `employee_number = ?` and takes first() with no ORDER BY. HR (employees.manage) sets an ordinary
 * employee's employee_number to the CEO's login email; the lookup then resolves the CEO's email to the wrong account
 * (that row sits first in the heap: it was created before the CEO's), the password never matches and the CEO cannot
 * log in (denial of service against any account).
 * SAFE behaviour: a login string resolves to exactly one account, deterministically, and an email always resolves to the
 * account that owns that email. Either fix satisfies the test: refuse an employee_number that looks like an email / equals
 * an existing login email (422), or prefer the email match (or refuse ambiguous matches by never letting them arise).
 * Observable: after HR's attempt, POST /auth/login {login: ceo email, password} → 200 as the CEO.
 * Tagged test FAILS today: the PATCH is accepted (200) and the CEO's login answers 422 (it resolves to the other row).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
});

function g24User(array $roles, ?string $email = null): User
{
    $employee = Employee::factory()->create($email === null ? [] : ['email' => $email]);

    return tap(User::factory()->forEmployee($employee)->create())->assignRole(['employee', ...$roles])->refresh();
}

it('G-24: an employee number equal to the CEO\'s email never hijacks the CEO\'s login', function () {
    $decoy = g24User([]);                         // created FIRST: first in the heap scan
    $hr = g24User(['hr']);
    $ceo = g24User(['ceo'], 'ceo@g24.test');

    Sanctum::actingAs($hr);
    $this->patchJson("/api/v1/employees/{$decoy->employee_id}", ['employee_number' => 'ceo@g24.test']);
    // Whatever the PATCH answered (a fix may refuse it with 422), the CEO must still log in as the CEO.

    app('auth')->forgetGuards();
    $login = $this->withoutToken()->postJson('/api/v1/auth/login', ['login' => 'ceo@g24.test', 'password' => 'password1']);

    expect($login->status())->toBe(200, 'G-24: the CEO\'s email resolved to another account ('.$login->status().')')
        ->and($login->json('data.user.id'))->toBe($ceo->id);
});

it('G-24 guard: an ordinary employee number still logs in', function () {
    $user = g24User([]);

    $this->withoutToken()->postJson('/api/v1/auth/login', ['login' => $user->employee->employee_number, 'password' => 'password1'])
        ->assertOk()->assertJsonPath('data.user.id', $user->id);
});
