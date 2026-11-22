<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, Low). Target: tests/Security/Identity/. P-A04 (Low): bcrypt silently truncates at 72
 * bytes and new passwords have no maximum (Password::defaults() = min 8, letters, numbers; ChangePasswordRequest /
 * ResetPasswordRequest). A long passphrase is accepted, but everything after byte 72 is ignored: an Arabic passphrase
 * (2 bytes per letter) effectively counts only about 36 characters, and any string sharing the first 72 bytes logs in.
 * SAFE behaviour (audit): reject passwords over 72 bytes (422 on `password`), OR hash with an algorithm that uses the
 * whole password (argon2id). Observable for both fixes: after POST /auth/change-password with a password longer than 72
 * bytes, a login with only its first 72 bytes FAILS (either the change was refused, or the hash covers all bytes).
 * Tagged test FAILS today: the change is accepted and the 72-byte prefix logs in (200).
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
    $this->user = tap(User::factory()->forEmployee(Employee::factory()->create(['email' => 'pa04@company.test']))->create())->assignRole('employee');
});

it('P-A04: the bytes after the 72nd still count (or the password is refused)', function () {
    // 36 Arabic letters (72 bytes in UTF-8) + an ASCII tail that bcrypt never sees.
    $prefix = str_repeat('كلمة', 9); // 36 letters, 72 bytes
    expect(strlen($prefix))->toBe(72);
    $password = $prefix.'Tail2026';

    Sanctum::actingAs($this->user);
    $change = $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'password1', 'password' => $password, 'password_confirmation' => $password,
    ]);
    expect($change->status())->toBeIn([200, 204, 422], 'setup: unexpected change-password status '.$change->status());

    app('auth')->forgetGuards();
    $login = $this->withoutToken()->postJson('/api/v1/auth/login', ['login' => 'pa04@company.test', 'password' => $prefix]);

    expect($login->status())->not->toBe(200, 'P-A04: the first 72 bytes alone logged in (bcrypt truncation)');
});

it('P-A04 guard: a normal password change still works', function () {
    Sanctum::actingAs($this->user);
    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'password1', 'password' => 'NewPassw0rd', 'password_confirmation' => 'NewPassw0rd',
    ])->assertSuccessful();

    app('auth')->forgetGuards();
    $this->withoutToken()->postJson('/api/v1/auth/login', ['login' => 'pa04@company.test', 'password' => 'NewPassw0rd'])->assertOk();
});
