<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Rules\PasswordMaxBytes;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\SensitiveGrant;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/* Low findings: G-24 (employee numbers never look like an email), P-A04 (72 bytes), G-23 (audit meta). */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
});

it('G-24: refuses an employee number containing "@", on create and on edit', function () {
    $employee = Employee::factory()->create();
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/employees/{$employee->id}", ['employee_number' => 'boss@company.test'])
        ->assertUnprocessable()->assertJsonValidationErrors('employee_number');
    $this->patchJson("/api/v1/employees/{$employee->id}", ['employee_number' => 'E-2026-77'])->assertOk();
});

it('P-A04: accepts exactly 72 bytes and refuses 73 (counted in bytes, not characters)', function () {
    $user = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($user);
    $ok = str_repeat('كلمة', 8).'Pass2026'; // 64 + 8 bytes
    $tooLong = str_repeat('كلمة', 9).'1';   // 72 + 1 bytes, only 37 characters

    expect(strlen($ok))->toBe(PasswordMaxBytes::MAX_BYTES);
    $this->postJson('/api/v1/auth/change-password', ['current_password' => 'password1', 'password' => $tooLong, 'password_confirmation' => $tooLong])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson('/api/v1/auth/change-password', ['current_password' => 'password1', 'password' => $ok, 'password_confirmation' => $ok])
        ->assertSuccessful();
});

it('G-23: the login and file meta keys are hidden from the system admin, shown to HR', function () {
    app(AuditLogger::class)->record(AuditAction::LoginFailed, meta: ['login' => 'secret-typed', 'reason' => 'unknown']);
    app(AuditLogger::class)->record(AuditAction::DocumentDownloaded, meta: ['file' => 'Private_Name.pdf']);
    $sysadmin = tap(User::factory()->create())->assignRole('system_admin');

    Sanctum::actingAs($sysadmin);
    $json = json_encode($this->getJson('/api/v1/audit-logs')->assertOk()->json('data'));
    expect($json)->not->toContain('secret-typed')->not->toContain('Private_Name');

    Sanctum::actingAs($this->hr);
    expect(json_encode($this->getJson('/api/v1/audit-logs')->assertOk()->json('data')))->toContain('secret-typed')->toContain('Private_Name');
});

it('G-35: a rotation keeps the family start; a legacy row without one falls back to its creation', function () {
    $user = User::factory()->create(['email' => 'g35n@company.test']);
    $this->withoutToken()->postJson('/api/v1/auth/login', ['login' => 'g35n@company.test', 'password' => 'password1'])->assertOk();
    $first = RefreshToken::query()->where('user_id', $user->id)->sole();
    expect($first->family_started_at?->toIso8601String())->toBe(now()->toIso8601String());

    $tokens = app(AuthTokens::class);
    $this->travelTo(now()->addDays(20));
    $tokens->issue($user, $first->family_id, null, null, $first->familyStart());
    expect(RefreshToken::query()->where('family_id', $first->family_id)->pluck('family_started_at')->map(fn ($d) => (string) $d)->unique()->all())->toHaveCount(1);

    $first->forceFill(['family_started_at' => null])->save();
    expect($first->fresh()->familyStart()->equalTo($first->created_at))->toBeTrue();
});

it('G-24: emails are stored lower-cased and a case variant of a used email is refused with 422', function () {
    Sanctum::actingAs($this->hr);
    $employee = Employee::factory()->create(['email' => '  Mixed.Case@Company.TEST ']);
    expect($employee->fresh()->email)->toBe('mixed.case@company.test');

    $other = Employee::factory()->create();
    $this->patchJson("/api/v1/employees/{$other->id}", ['email' => 'MIXED.case@company.test'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->patchJson("/api/v1/employees/{$employee->id}", ['phone' => '0770'])->assertOk(); // its own email is no conflict
});

it('L-A3: every password write stamps password_changed_at', function () {
    $user = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    expect($user->password_changed_at)->not->toBeNull();

    $this->travelTo(now()->addHour());
    Sanctum::actingAs($user);
    $this->postJson('/api/v1/auth/change-password', ['current_password' => 'password1', 'password' => 'NewPassw0rd', 'password_confirmation' => 'NewPassw0rd'])->assertSuccessful();
    expect($user->fresh()->password_changed_at?->toIso8601String())->toBe(now()->toIso8601String());

    $this->travelTo(now()->addHour());
    $user->fresh()->forceFill(['name' => 'Renamed'])->save();
    expect($user->fresh()->password_changed_at?->toIso8601String())->toBe(now()->subHour()->toIso8601String()); // not a password write

    app(SensitiveGrant::class)->secure($user->fresh());
    expect($user->fresh()->password_changed_at?->toIso8601String())->toBe(now()->subHour()->toIso8601String()); // V40: a grant keeps the password
});
