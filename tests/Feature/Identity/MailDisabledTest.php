<?php

declare(strict_types=1);

/*
 * The client has no email service (MAIL_ENABLED=false, config hr.mail.enabled): everything still works without email.
 *  - forgot-password: 422 on `email` ("contact HR") for EVERY address (no enumeration), nothing sent, still throttled;
 *  - an email change (HR's employee edit, the server command) applies at once: nothing could be confirmed by email;
 *  - hr:production-check reports email as disabled instead of failing on MAIL_MAILER;
 *  - HR's in-app temporary password works and is audited.
 * phpunit.xml keeps MAIL_ENABLED=true, so every other test still covers the mail-on behaviour.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Actions\CreateEmployeeAccount;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Notifications\ConfirmEmailChange;
use Modules\Identity\Notifications\EmailChangeRequestedNotice;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

require_once dirname(__DIR__).'/Employees/Support/helpers.php';

beforeEach(function () {
    config(['hr.mail.enabled' => false]);
});

it('answers forgot-password with the same "contact HR" 422 for a known and an unknown address, sending nothing', function (string $locale, string $text) {
    Notification::fake();
    User::factory()->create(['email' => 'known@company.test']);

    $known = $this->withHeader('Accept-Language', $locale)->postJson('/api/v1/auth/forgot-password', ['email' => 'known@company.test'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email' => $text]);
    $unknown = $this->withHeader('Accept-Language', $locale)->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@company.test'])
        ->assertUnprocessable();

    expect($unknown->json())->toBe($known->json())
        ->and(DB::table('password_reset_tokens')->whereIn('email', ['known@company.test', 'nobody@company.test'])->exists())->toBeFalse();
    Notification::assertNothingSent();
})->with([
    'en' => ['en', 'contact HR'],
    'ar' => ['ar', 'الموارد البشرية'],
]);

it('keeps forgot-password throttled while email is off', function () {
    foreach (range(1, 6) as $_) {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'x@company.test'])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'x@company.test'])->assertTooManyRequests();
});

it('still validates the address first (a malformed one is the normal 422)', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('applies HR\'s edit of an employee\'s email at once: login and record, signed out everywhere, audited', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $employee = Employee::factory()->create(['email' => 'before@company.test']);
    $account = User::factory()->forEmployee($employee)->create(['email' => 'before@company.test']);
    $account->createToken('web');
    Sanctum::actingAs(userWithRoles([Role::Hr]));

    $this->patchJson("/api/v1/employees/{$employee->id}", ['email' => 'changed@example.com'])->assertOk();

    $account->refresh();
    expect($employee->fresh()?->email)->toBe('changed@example.com')
        ->and($account->email)->toBe('changed@example.com')
        ->and($account->pending_email)->toBeNull()
        ->and($account->email_changed_at)->not->toBeNull()
        ->and($account->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('subject_id', $account->id)->where('meta->email_change', 'applied')->where('meta->mail_disabled', true)->exists())->toBeTrue();
    Notification::assertNothingSent();
});

it('applies a server-side change (identity:change-email) at once too', function () {
    $user = User::factory()->create(['email' => 'old@company.test']);

    $this->artisan('identity:change-email', ['email' => 'old@company.test', 'new' => 'new@company.test'])
        ->expectsOutputToContain('switched off')->assertSuccessful();

    expect($user->fresh()?->email)->toBe('new@company.test');
});

it('passes the production check with email disabled (reported, not failed), and checks the mailer when it is on', function () {
    config([
        'app.env' => 'production', 'app.debug' => false, 'mail.default' => 'log',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)), 'hr.complaints.key_file' => null,
        'filesystems.disks.local.serve' => false, 'hr.auth.refresh_cookie.secure' => true,
        'cors.allowed_origins' => ['https://hr.example.com'], 'hr.frontend_url' => 'https://hr.example.com',
    ]);
    app()['env'] = 'production';

    $this->artisan('hr:production-check')->expectsOutputToContain('email is disabled')->assertSuccessful();

    config(['hr.mail.enabled' => true]);
    $this->artisan('hr:production-check')->expectsOutputToContain('MAIL_MAILER')->assertFailed();
});

it('lets HR issue an in-app temporary password with email off: it signs in and is audited', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Sanctum::actingAs(userWithRoles([Role::Hr]));
    // A brand-new account (H-01): created by the system with a temporary password, never signed in.
    $target = app(CreateEmployeeAccount::class)->handle(Employee::factory()->create(), 'fresh@company.test')['user'];

    $password = (string) $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertOk()->json('data.temporary_password');

    expect(Hash::check($password, (string) $target->fresh()?->password))->toBeTrue()
        ->and(AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->where('subject_id', $target->id)->exists())->toBeTrue();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/login', ['login' => 'fresh@company.test', 'password' => $password])->assertOk();
});

it('queues the email-change mails only after the change commits (mail on)', function () {
    expect((new ConfirmEmailChange('token', 'en'))->afterCommit)->toBeTrue()
        ->and((new EmailChangeRequestedNotice('new@company.test', 'en'))->afterCommit)->toBeTrue();
});
