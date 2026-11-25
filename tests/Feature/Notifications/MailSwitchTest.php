<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\EmailNotification;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\World;

/*
 * No-email mode (MAIL_ENABLED, hr.mail.enabled; off by default, on in phpunit.xml): off → no email is queued or sent
 * anywhere, in-app notices still go out, resets never rely on a link (two-person path; sensitive accounts on the server:
 * identity:reset-password); on → email as before. A mail failure never fails or rolls back the action.
 */

function msDelegation(World $w, $delegate): array
{
    return ['delegate_employee_id' => $delegate->id, 'starts_on' => '2026-11-26', 'ends_on' => '2026-11-30', 'reason' => 'Travel'];
}

function msBrokenMailer(): void
{
    config([
        'mail.mailers.broken' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 2],
        'mail.default' => 'broken',
    ]);
}

describe('workflow notices', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-25 10:00:00');
        $this->w = World::build();
        $this->delegate = World::employee($this->w->it);
        $this->delegateUser = World::user($this->delegate);
        $this->managerUser = World::user($this->w->manager);
    });

    it('with email off: the in-app notice goes out and no email is queued or sent', function () {
        config(['hr.mail.enabled' => false]);
        Notification::fake();

        Sanctum::actingAs($this->managerUser);
        $this->postJson('/api/v1/delegations', msDelegation($this->w, $this->delegate))->assertCreated();

        Notification::assertSentTo($this->delegateUser, InAppNotification::class);
        Notification::assertNotSentTo($this->delegateUser, EmailNotification::class);
        Notification::assertSentTimes(EmailNotification::class, 0);
    });

    it('with email on: the email copy is sent as before', function () {
        Notification::fake();

        Sanctum::actingAs($this->managerUser);
        $this->postJson('/api/v1/delegations', msDelegation($this->w, $this->delegate))->assertCreated();

        Notification::assertSentTo($this->delegateUser, InAppNotification::class);
        Notification::assertSentTo($this->delegateUser, EmailNotification::class);
    });

    it('an email copy queued before the switch went off is dropped at send time', function () {
        config(['hr.mail.enabled' => false]);

        expect((new EmailNotification(new NotificationMessage(kind: 'x', titleKey: 'a', bodyKey: 'b')))->via($this->delegateUser))->toBe([]);
    });

    it('a failing mail transport never fails the action: committed, in-app delivered, the email job fails on its own', function () {
        config(['queue.default' => 'database']); // production queue
        msBrokenMailer();

        Sanctum::actingAs($this->managerUser);
        $this->postJson('/api/v1/delegations', msDelegation($this->w, $this->delegate))->assertCreated();

        expect(Delegation::query()->where('delegate_employee_id', $this->delegate->id)->exists())->toBeTrue()
            ->and(DB::table('notifications')->where('notifiable_id', $this->delegateUser->id)->exists())->toBeTrue()
            ->and(DB::table('jobs')->count())->toBeGreaterThan(0);

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        expect(Delegation::query()->where('delegate_employee_id', $this->delegate->id)->exists())->toBeTrue();
    });
});

describe('password resets', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
        $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
        $this->staff = tap(User::factory()->forEmployee()->create(['last_login_at' => now()->subDay()]))->assignRole('employee');
    });

    it('with email off: an established ordinary account with an email takes the two-person path, no link', function () {
        config(['hr.mail.enabled' => false]);
        Notification::fake();

        Sanctum::actingAs($this->hr);
        $id = $this->postJson("/api/v1/users/{$this->staff->id}/temporary-password")->assertStatus(202)->json('data.id');
        Sanctum::actingAs($this->ceo);
        $password = $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk()->json('data.temporary_password');

        expect(Hash::check($password, $this->staff->fresh()->password))->toBeTrue()
            ->and($this->staff->fresh()->must_change_password)->toBeFalse(); // V36
        Notification::assertNotSentTo($this->staff, ResetPassword::class);
    });

    it('with email off: a sensitive account is refused in the app (server only), no request, no link', function () {
        config(['hr.mail.enabled' => false]);
        Notification::fake();
        $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);

        Sanctum::actingAs($this->ceo);
        $this->postJson("/api/v1/users/{$deputy->id}/temporary-password")
            ->assertUnprocessable()->assertJsonPath('errors.user.0', __('identity.sensitive_reset_on_server'));

        expect(PasswordResetRequest::query()->where('user_id', $deputy->id)->exists())->toBeFalse();
        Notification::assertNothingSentTo($deputy);
    });

    it('with email off: granting a sensitive role still rotates the password and revokes sessions, but sends no link', function () {
        config(['hr.mail.enabled' => false]);
        Notification::fake();
        $hash = $this->staff->password;
        $this->staff->createToken('web');

        $this->artisan('identity:grant-role', ['email' => $this->staff->email, 'role' => 'hr'])->assertSuccessful();

        expect($this->staff->fresh()->password)->not->toBe($hash)->and($this->staff->tokens()->count())->toBe(0);
        Notification::assertNotSentTo($this->staff, ResetPassword::class);
    });

    it('with email on: a failing transport never fails an HR reset (link_sent, audited)', function () {
        msBrokenMailer();

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/users/{$this->staff->id}/temporary-password")->assertOk()->assertJsonPath('data.sent', true);

        expect(AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->where('subject_id', $this->staff->id)->exists())->toBeTrue();
    });

    it('identity:reset-password prints a one-time password once, signs out everywhere, audits and tells the holder', function () {
        $this->staff->createToken('web');

        $this->artisan('identity:reset-password', ['email' => strtoupper((string) $this->hr->email)])->assertSuccessful();

        $audit = AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->where('subject_id', $this->hr->id)->sole();
        expect($audit->meta['reason'] ?? null)->toBe('server_reset')
            ->and($this->hr->fresh()->must_change_password)->toBeFalse()
            ->and($this->hr->tokens()->count())->toBe(0)
            ->and(DB::table('notifications')->where('notifiable_id', $this->hr->id)->where('type', 'identity.temporary_password_issued')->exists())->toBeTrue();
    });

    it('identity:reset-password: the printed password works; unknown and disabled accounts get the same refusal', function () {
        Artisan::call('identity:reset-password', ['email' => $this->hr->email]);
        $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));
        $password = $lines[1] ?? '';

        expect(Hash::check($password, $this->hr->fresh()->password))->toBeTrue();

        $off = User::factory()->create(['is_active' => false]);
        $hash = $off->password;
        $this->artisan('identity:reset-password', ['email' => $off->email])->expectsOutput('No active account with that e-mail.')->assertFailed();
        $this->artisan('identity:reset-password', ['email' => 'nobody@example.test'])->expectsOutput('No active account with that e-mail.')->assertFailed();
        expect($off->fresh()->password)->toBe($hash);
    });
});
