<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Actions\UpdateEmployee;
use Modules\Identity\Models\User;
use Modules\Identity\Notifications\ConfirmEmailChange;
use Modules\Identity\Notifications\EmailChangeRequestedNotice;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Shared\Models\AuditLog;

/*
| V21: the login e-mail of a sensitive account (ceo, deputy_ceo, hr, system_admin) follows V7. HR can't redirect the
| CEO's e-mail and take the account over through a reset link; every such change notifies the CEO and the Deputy.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $this->ceo = tap(User::factory()->forEmployee()->create(['email' => 'ceo@x.test']))->assignRole(['employee', 'ceo']);
    $this->deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $this->ceo->employee?->update(['email' => 'ceo@x.test']);
});

it('refuses HR an e-mail change on a sensitive account (403 before validation); other fields stay editable', function (string $who) {
    $target = match ($who) {
        'ceo' => $this->ceo,
        'deputy' => $this->deputy,
        default => tap(User::factory()->forEmployee()->create())->assignRole(['employee', $who]),
    };
    $before = $target->fresh()->email;
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/employees/{$target->employee_id}", ['email' => 'hr.private@x.test'])->assertForbidden();
    $this->patchJson("/api/v1/employees/{$target->employee_id}", ['email' => 'not-an-email'])->assertForbidden(); // no validation leak
    expect($target->fresh()->email)->toBe($before);

    $this->patchJson("/api/v1/employees/{$target->employee_id}", ['phone' => '07700000000'])->assertOk();
})->with(['ceo', 'deputy', 'hr', 'system_admin']);

it('turns HR\'s change of an ordinary employee\'s e-mail into a pending change (G-41); no CEO / Deputy notice', function () {
    $staff = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    $old = $staff->email;
    Sanctum::actingAs($this->hr);

    $this->patchJson("/api/v1/employees/{$staff->employee_id}", ['email' => 'new.staff@x.test'])->assertOk();

    expect($staff->fresh()->email)->toBe($old)
        ->and($staff->fresh()->pending_email)->toBe('new.staff@x.test')
        ->and($this->ceo->notifications()->count())->toBe(0);
});

it('never changes a sensitive account\'s e-mail in the action, whoever asks (decision (e))', function (?string $who) {
    $employee = $this->ceo->employee()->firstOrFail();
    $actor = $who === null ? null : $this->{$who};

    expect(fn () => app(UpdateEmployee::class)->handle($employee, ['email' => 'x@x.test'], null, $actor))->toThrow(AuthorizationException::class);
    expect($this->ceo->fresh()->email)->toBe('ceo@x.test')
        ->and($this->ceo->fresh()->pending_email)->toBeNull();
})->with(['hr', 'deputy', 'ceo', null]);

it('changes it only through the server command and the new address\'s confirmation; the CEO and the Deputy are told', function () {
    Notification::fake();

    $this->artisan('identity:change-email', ['email' => 'ceo@x.test', 'new' => 'not-an-email'])->assertFailed();
    $this->artisan('identity:change-email', ['email' => 'nobody@x.test', 'new' => 'a@x.test'])->assertFailed();
    $this->artisan('identity:change-email', ['email' => 'ceo@x.test', 'new' => $this->deputy->email])->assertFailed(); // taken
    $this->artisan('identity:change-email', ['email' => 'ceo@x.test', 'new' => 'ceo.new@x.test'])->assertSuccessful();

    expect($this->ceo->fresh()->email)->toBe('ceo@x.test'); // not before the confirmation
    $token = null;
    Notification::assertSentOnDemand(ConfirmEmailChange::class, function ($n, $channels, $notifiable) use (&$token): bool {
        $token = $n->token;

        return $notifiable->routes['mail'] === 'ceo.new@x.test';
    });
    Notification::assertSentOnDemand(EmailChangeRequestedNotice::class, fn ($n, $c, $notifiable): bool => $notifiable->routes['mail'] === 'ceo@x.test');
    expect(AuditLog::query()->where('subject_id', $this->ceo->id)->get()->contains(fn ($e) => ($e->meta['via'] ?? null) === 'console'))->toBeTrue();

    $this->ceo->createToken('web');
    $this->postJson('/api/v1/auth/confirm-email', ['token' => $token])->assertOk();

    $ceo = $this->ceo->fresh();
    expect($ceo->email)->toBe('ceo.new@x.test')
        ->and($ceo->employee?->email)->toBe('ceo.new@x.test')
        ->and($ceo->pending_email)->toBeNull()
        ->and($ceo->tokens()->count())->toBe(0); // signed out everywhere
    Notification::assertSentTo($this->deputy, InAppNotification::class, fn ($n): bool => $n->message->kind === 'identity.sensitive_email_changed');

    // The token is single-use.
    $this->postJson('/api/v1/auth/confirm-email', ['token' => $token])->assertUnprocessable()->assertJsonValidationErrors('token');
});

it('expires the confirmation link after 24 h', function () {
    Notification::fake();
    $this->travelTo('2026-11-21 10:00:00');
    $this->artisan('identity:change-email', ['email' => 'ceo@x.test', 'new' => 'ceo.new@x.test'])->assertSuccessful();
    $token = null;
    Notification::assertSentOnDemand(ConfirmEmailChange::class, function ($n) use (&$token): bool {
        $token = $n->token;

        return true;
    });

    $this->travelTo('2026-11-22 10:01:00');
    $this->postJson('/api/v1/auth/confirm-email', ['token' => $token])->assertUnprocessable();
    expect($this->ceo->fresh()->email)->toBe('ceo@x.test');
});

it('blocks reset links for 72 h after a confirmed change (G-41 (3))', function () {
    Notification::fake();
    $staff = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    $staff->forceFill(['email_changed_at' => now()->subHours(71), 'last_login_at' => now()->subDay()])->save();

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $staff->email])->assertOk(); // same answer, no mail
    Notification::assertNotSentTo($staff, ResetPassword::class);

    Sanctum::actingAs($this->hr);
    $this->postJson("/api/v1/users/{$staff->id}/temporary-password")
        ->assertUnprocessable()->assertJsonPath('errors.user.0', __('identity.reset_blocked_recent_email_change'));

    $staff->forceFill(['email_changed_at' => now()->subHours(73)])->save();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => $staff->email])->assertOk();
    Notification::assertSentTo($staff, ResetPassword::class);
});
