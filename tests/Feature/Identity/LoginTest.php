<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    RateLimiter::clear('login:ali@company.test|127.0.0.1');
});

it('logs in by email and returns a token, roles, permissions and the password flag', function () {
    $this->travelTo(now()->startOfMinute());
    $user = tap(User::factory()->create(['email' => 'ali@company.test']))->assignRole('hr');

    $response = $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_in', 900)
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonPath('data.user.roles', ['hr'])
        ->assertJsonPath('data.user.must_change_password', false);

    expect($response->json('data.user.permissions'))->toContain('employees.manage')
        ->and($response->json('data.token'))->toBeString()
        ->and($user->fresh()->last_login_at?->equalTo(now()))->toBeTrue()
        ->and($user->tokens()->count())->toBe(1);

    $this->withToken($response->json('data.token'))->getJson('/api/v1/auth/me')->assertOk();
});

it('matches the email case-insensitively', function () {
    User::factory()->create(['email' => 'ali@company.test']);

    $this->postJson('/api/v1/auth/login', ['login' => 'ALI@Company.test', 'password' => 'password1'])->assertOk();
});

it('logs in by employee number', function () {
    $employee = Employee::factory()->minimal()->create(['employee_number' => 'E12345']);
    $user = User::factory()->forEmployee($employee)->create();

    $this->postJson('/api/v1/auth/login', ['login' => 'E12345', 'password' => 'password1'])
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->id);
});

it('lets a user with a temporary password log in; V36: no forced change, the deprecated flag is always false', function () {
    User::factory()->mustChangePassword()->create(['email' => 'ali@company.test']); // a legacy row still flagged

    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])
        ->assertOk()
        ->assertJsonPath('data.user.must_change_password', false);
});

it('audit-logs a successful login', function () {
    $user = User::factory()->create(['email' => 'ali@company.test']);

    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertOk();

    $entry = AuditLog::query()->where('action', AuditAction::LoginSucceeded)->sole();
    expect($entry->actor_user_id)->toBe($user->id)->and($entry->subject_id)->toBe($user->id);
});

it('returns the same generic error for a wrong password, an unknown login and a disabled account', function (string $login, string $password) {
    User::factory()->create(['email' => 'ali@company.test']);
    User::factory()->inactive()->create(['email' => 'off@company.test']);

    $this->postJson('/api/v1/auth/login', ['login' => $login, 'password' => $password])
        ->assertUnprocessable()
        ->assertJsonPath('errors.login.0', __('identity.login_failed'));
})->with([
    'wrong password' => ['ali@company.test', 'wrong-pass1'],
    'unknown login' => ['nobody@company.test', 'password1'],
    'disabled account' => ['off@company.test', 'password1'],
]);

it('does not issue a token to a disabled account', function () {
    $user = User::factory()->inactive()->create(['email' => 'off@company.test']);

    $this->postJson('/api/v1/auth/login', ['login' => 'off@company.test', 'password' => 'password1'])->assertUnprocessable();

    expect($user->tokens()->count())->toBe(0);
});

it('audit-logs failed logins with the identifier and reason but never the password', function () {
    User::factory()->create(['email' => 'ali@company.test']);
    User::factory()->inactive()->create(['email' => 'off@company.test']);

    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'secret-guess9']);
    $this->postJson('/api/v1/auth/login', ['login' => 'off@company.test', 'password' => 'password1']);

    $entries = AuditLog::query()->where('action', AuditAction::LoginFailed)->orderBy('occurred_at')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->meta)->toBe(['login' => 'ali@company.test', 'reason' => 'invalid_credentials'])
        ->and($entries[1]->meta)->toBe(['login' => 'off@company.test', 'reason' => 'account_disabled'])
        ->and(json_encode($entries->toArray()))->not->toContain('secret-guess9');
});

it('locks the login for a minute after 5 failed attempts, audits it, then allows it again', function () {
    $this->travelTo(now()->startOfMinute());
    User::factory()->create(['email' => 'ali@company.test']);

    foreach (range(1, 5) as $ignored) {
        $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'wrong-pass1'])->assertUnprocessable();
    }

    // Even the right password is refused while locked.
    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])
        ->assertTooManyRequests()
        ->assertJsonValidationErrors('login');

    expect(AuditLog::query()->where('action', AuditAction::LoginThrottled)->sole()->meta)
        ->toBe(['login' => 'ali@company.test']);

    $this->travel(61)->seconds();

    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertOk();
});

it('counts failed attempts per login, so another login is not locked', function () {
    User::factory()->create(['email' => 'ali@company.test']);
    User::factory()->create(['email' => 'sara@company.test']);

    foreach (range(1, 5) as $ignored) {
        $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'wrong-pass1']);
    }

    $this->postJson('/api/v1/auth/login', ['login' => 'sara@company.test', 'password' => 'password1'])->assertOk();
    RateLimiter::clear('login:sara@company.test|127.0.0.1');
});

it('resets the failure counter after a successful login', function () {
    User::factory()->create(['email' => 'ali@company.test']);

    foreach (range(1, 4) as $ignored) {
        $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'wrong-pass1']);
    }
    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertOk();

    foreach (range(1, 4) as $ignored) {
        $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'wrong-pass1'])->assertUnprocessable();
    }
    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertOk();
});

it('validates the input', function () {
    $this->postJson('/api/v1/auth/login', [])->assertUnprocessable()->assertJsonValidationErrors(['login', 'password']);
});

it('answers in English when asked', function () {
    $this->withHeader('Accept-Language', 'en')
        ->postJson('/api/v1/auth/login', ['login' => 'nobody@company.test', 'password' => 'password1'])
        ->assertJsonPath('errors.login.0', 'The login details are incorrect.');
});
