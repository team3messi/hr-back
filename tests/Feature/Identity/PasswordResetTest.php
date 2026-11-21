<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(fn () => Notification::fake());

it('emails a reset link to an active account, pointing at the frontend', function () {
    config(['hr.frontend_url' => 'https://hr.example', 'hr.password_reset_path' => '/auth/reset']);
    $user = User::factory()->create(['email' => 'ali@company.test']);

    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ali@company.test'])
        ->assertOk()
        ->assertJsonPath('message', __('identity.reset_link_sent'));

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $url = $notification->toMail($user)->actionUrl;

        return $url === 'https://hr.example/auth/reset?'.http_build_query(['token' => $notification->token, 'email' => 'ali@company.test']);
    });
});

it('gives the same response and sends nothing for unknown or disabled accounts', function (string $email) {
    User::factory()->inactive()->create(['email' => 'off@company.test']);

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])
        ->assertOk()
        ->assertJsonPath('message', __('identity.reset_link_sent'));

    Notification::assertNothingSent();
})->with(['nobody@company.test', 'off@company.test']);

it('validates the forgot-password email', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('resets the password with a valid token, clears the flag and logs out every device', function () {
    $user = User::factory()->mustChangePassword()->create(['email' => 'ali@company.test']);
    $user->createToken('a');
    $token = Password::broker()->createToken($user);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'email' => 'ali@company.test', 'password' => 'newPass99', 'password_confirmation' => 'newPass99',
    ])->assertOk();

    $user->refresh();
    expect(Hash::check('newPass99', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeFalse()
        ->and($user->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', AuditAction::PasswordReset)->sole()->subject_id)->toBe($user->id);
});

it('rejects an invalid token', function () {
    User::factory()->create(['email' => 'ali@company.test']);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => 'bogus', 'email' => 'ali@company.test', 'password' => 'newPass99', 'password_confirmation' => 'newPass99',
    ])->assertUnprocessable()->assertJsonPath('errors.email.0', __('identity.reset_token_invalid'));
});

it('rejects a reset for a disabled account', function () {
    $user = User::factory()->inactive()->create(['email' => 'off@company.test']);
    $token = Password::broker()->createToken($user);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'email' => 'off@company.test', 'password' => 'newPass99', 'password_confirmation' => 'newPass99',
    ])->assertUnprocessable();

    expect(Hash::check('password1', $user->fresh()->password))->toBeTrue();
});

it('validates the reset input and password rules', function () {
    $this->postJson('/api/v1/auth/reset-password', ['email' => 'x', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token', 'email', 'password']);
});

it('rate-limits forgot-password and reset-password to 6 requests per minute', function (string $uri) {
    foreach (range(1, 6) as $ignored) {
        expect($this->postJson($uri, ['email' => 'nobody@company.test'])->status())->not->toBe(429);
    }

    $this->postJson($uri, ['email' => 'nobody@company.test'])->assertTooManyRequests();
})->with(['/api/v1/auth/forgot-password', '/api/v1/auth/reset-password']);

it('tells the CEO and the Deputy CEO when a sensitive account resets its password by e-mail link (V21 / V9)', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole('ceo');
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole('deputy_ceo');
    $admin = tap(User::factory()->create(['email' => 'admin@company.test']))->assignRole('system_admin');
    $plain = User::factory()->create(['email' => 'plain@company.test']);

    foreach ([$admin, $plain] as $user) {
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => Password::broker()->createToken($user), 'email' => $user->email, 'password' => 'newPass99', 'password_confirmation' => 'newPass99',
        ])->assertOk();
    }

    $kind = fn (object $n): bool => $n instanceof InAppNotification && $n->message->kind === 'identity.sensitive_password_reset';
    Notification::assertSentToTimes($ceo, InAppNotification::class, 1); // only for the sensitive account
    Notification::assertSentTo($ceo, InAppNotification::class, $kind);
    Notification::assertSentTo($deputy, InAppNotification::class, $kind);
});
