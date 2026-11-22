<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of P-A04). Target: tests/Security/Identity/.
 * Fix under review: Rules/PasswordMaxBytes.php; applied in ChangePasswordRequest.php:28 and ResetPasswordRequest.php:21.
 * The spec only exercises change-password. This probe pins the reset-link path (POST /auth/reset-password) and the
 * exact boundary (72 bytes accepted, 73 refused). Temporary passwords are server-generated (TemporaryPasswordGenerator);
 * account creation never takes a password (CreateUserAccount / CreateEmployeeAccount), so no other input path exists.
 * SAFE behaviour: a 73-byte password is refused (422 on `password`) on reset-password; 72 bytes is accepted.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->user = tap(User::factory()->forEmployee(Employee::factory()->create(['email' => 'pa04r@company.test']))->create())->assignRole('employee');
});

it('P-A04 bypass: reset-password refuses a 73-byte password', function () {
    $password = str_repeat('كلمة', 8).'abcdefg1'; // 64 + 8 = 72 bytes
    $tooLong = $password.'Z';                    // 73 bytes
    expect(strlen($tooLong))->toBe(73);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => Password::broker()->createToken($this->user), 'email' => 'pa04r@company.test',
        'password' => $tooLong, 'password_confirmation' => $tooLong,
    ])->assertUnprocessable()->assertJsonValidationErrors('password');
});

it('P-A04 bypass guard: reset-password accepts exactly 72 bytes', function () {
    $password = str_repeat('كلمة', 8).'abcdefg1';
    expect(strlen($password))->toBe(72);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => Password::broker()->createToken($this->user), 'email' => 'pa04r@company.test',
        'password' => $password, 'password_confirmation' => $password,
    ])->assertOk();
});
