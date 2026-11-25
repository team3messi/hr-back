<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (V37, client decision 2026-11-25: the client has no email). Specs first; built and untagged 2026-11-25.
 * Contract: config hr.mail.enabled (env MAIL_ENABLED, default false). With mail OFF:
 *  (1) POST auth/forgot-password sends nothing and answers the SAME status and body for an existing and an unknown
 *      email (no account enumeration); still throttled at 6 a minute;
 *  (2) an email change made by HR (PATCH employees/{id}, UpdateEmployee → G-41) applies at once (no confirmation
 *      link), is audited, and signs the account out everywhere (tokens and refresh tokens revoked); a SENSITIVE
 *      account's email still cannot be changed through the API (there is no self-service email change);
 *  (3) hr:production-check passes with MAIL_ENABLED=false and no mail server (the log mailer); with MAIL_ENABLED=true
 *      a non-delivering mailer still fails (MAIL_MAILER);
 *  (4) no notification goes through the mail channel anywhere, while the in-app copy still does;
 *  (5) HR's in-app reset of a used account works without email (no "link sent"; the reset completes in the app, the
 *      new password signs in) and is audited;
 *  (6) HR resetting a USED ordinary account goes through the two-person request: 202, no link and no readable
 *      password until the CEO / Deputy approves; a SENSITIVE account is refused in the app (only the server command
 *      identity:reset-password resets it), with no request created and no password returned.
 * World: tests/Feature/Complaints/Core/Support/CoreWorld.php.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-25 10:00:00');
    $this->w = CoreWorld::build();
    config(['hr.mail.enabled' => false]);
});

/** @return list<string> "class → channels" for every notification sent through the mail channel (fake) */
function noMailSent(): array
{
    $hits = [];
    foreach (Notification::sentNotifications() as $byNotifiable) {
        foreach ($byNotifiable as $byId) {
            foreach ($byId as $class => $sends) {
                foreach ($sends as $send) {
                    if (in_array('mail', (array) ($send['channels'] ?? []), true)) {
                        $hits[] = $class.' → '.implode(',', (array) $send['channels']);
                    }
                }
            }
        }
    }

    return $hits;
}

it('NO-EMAIL: hr.mail.enabled exists and defaults to false (env MAIL_ENABLED)', function () {
    $file = (string) file_get_contents(config_path('hr.php'));
    expect(str_contains($file, "'MAIL_ENABLED'"))->toBeTrue('NO-EMAIL: config/hr.php does not read MAIL_ENABLED')
        ->and(preg_match("/env\\('MAIL_ENABLED',\\s*false\\)/", $file))->toBe(1, 'NO-EMAIL: MAIL_ENABLED does not default to false');
});

it('NO-EMAIL (1): forgot-password sends nothing and answers the same for an existing and an unknown email; still throttled', function () {
    Notification::fake();
    Mail::fake();
    $known = $this->w->employee->email;
    $unknown = 'nobody-'.bin2hex(random_bytes(4)).'@example.test';

    $a = $this->postJson('/api/v1/auth/forgot-password', ['email' => $known]);
    $b = $this->postJson('/api/v1/auth/forgot-password', ['email' => $unknown]);
    expect($a->status())->toBe($b->status(), 'NO-EMAIL (1): the status reveals whether the account exists')
        ->and($a->json())->toBe($b->json(), 'NO-EMAIL (1): the body reveals whether the account exists')
        ->and(noMailSent())->toBe([], 'NO-EMAIL (1): a mail was sent with mail off');
    Notification::assertNothingSent();
    Mail::assertNothingOutgoing();

    for ($i = 3; $i <= 6; $i++) {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $unknown]);
    }
    expect($this->postJson('/api/v1/auth/forgot-password', ['email' => $unknown])->status())->toBe(429, 'NO-EMAIL (1): the 7th request in a minute is not throttled');
});

it('NO-EMAIL (2): an email change by HR applies at once, is audited and signs the account out; a sensitive account is refused', function () {
    Notification::fake();
    $target = $this->w->colleague->fresh();
    $target->createToken('old-device');
    DB::table('refresh_tokens')->insert(['id' => (string) Str::uuid7(), 'user_id' => $target->id, 'token_hash' => hash('sha256', 'r'.bin2hex(random_bytes(8))),
        'family_id' => (string) Str::uuid7(), 'created_at' => now(), 'updated_at' => now()]);
    $audits = DB::table('audit_logs')->where('subject_id', $target->id)->count();

    Sanctum::actingAs($this->w->hr->fresh());
    $r = $this->patchJson("/api/v1/employees/{$target->employee_id}", ['email' => 'new.address@example.test']);
    expect($r->status())->toBe(200, 'NO-EMAIL (2): HR could not change the email ('.$r->status().')');
    $target->refresh();
    expect($target->email)->toBe('new.address@example.test', 'NO-EMAIL (2): the change did not apply at once')
        ->and($target->pending_email)->toBeNull('NO-EMAIL (2): the change waits for a confirmation link that cannot arrive')
        ->and(DB::table('audit_logs')->where('subject_id', $target->id)->count())->toBeGreaterThan($audits, 'NO-EMAIL (2): the change is not audited')
        ->and($target->tokens()->count())->toBe(0, 'NO-EMAIL (2): an access token survived the email change')
        ->and(DB::table('refresh_tokens')->where('user_id', $target->id)->whereNull('revoked_at')->count())->toBe(0, 'NO-EMAIL (2): a refresh token survived the email change')
        ->and(noMailSent())->toBe([]);

    // A sensitive account (hr) still cannot get a new email through the API.
    $sensitive = $this->w->admin->fresh();
    $before = $sensitive->email;
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->hr->fresh());
    expect($this->patchJson("/api/v1/employees/{$sensitive->employee_id}", ['email' => 'hr.new@example.test'])->status())->toBeIn([403, 422], 'NO-EMAIL (2): a sensitive account\'s email changed through the API')
        ->and($sensitive->fresh()->email)->toBe($before)
        ->and($sensitive->fresh()->pending_email)->toBeNull();
});

it('NO-EMAIL (3): the production check passes with mail off and no mail server; with mail on, a non-delivering mailer still fails', function () {
    config([
        'app.debug' => false, 'app.env' => 'production', 'mail.default' => 'log',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)), 'filesystems.disks.local.serve' => false,
        'hr.auth.refresh_cookie.secure' => true, 'cors.allowed_origins' => ['https://hr.example.com'], 'hr.frontend_url' => 'https://hr.example.com',
    ]);
    app()['env'] = 'production';
    DB::table('users')->update(['password' => Hash::make('Str0ng-'.bin2hex(random_bytes(8)))]);

    $code = Artisan::call('hr:production-check');
    expect($code)->toBe(0, "NO-EMAIL (3): mail off with the log mailer fails the check:\n".Artisan::output());

    config(['hr.mail.enabled' => true]);
    $code = Artisan::call('hr:production-check');
    expect($code)->not->toBe(0, 'NO-EMAIL (3): mail on with the log mailer passes the check')
        ->and(Artisan::output())->toContain('MAIL_MAILER');
});

it('NO-EMAIL (4): with mail off no notification uses the mail channel; the in-app copy is still sent', function () {
    Notification::fake();
    Mail::fake();
    $user = $this->w->employee->fresh();
    expect($user->email)->not->toBeNull('setup: the recipient has an email');

    app(Notifier::class)->send([$user], new NotificationMessage(
        kind: 'test_kind', titleKey: 'http.forbidden', bodyKey: 'http.forbidden', subjectType: 'user', subjectId: $user->id, urlPath: null,
    ));
    // And a real flow that notifies the user (a temporary password issued to a brand-new account informs its owner).
    $fresh = CoreWorld::user($this->w->ops);
    $fresh->forceFill(['last_login_at' => null])->save();
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/users/{$fresh->id}/temporary-password");

    expect(noMailSent())->toBe([], "NO-EMAIL (4): mail-channel notifications were sent:\n".implode("\n", noMailSent()));
    Mail::assertNothingOutgoing();
    $inApp = 0;
    foreach (Notification::sentNotifications() as $byNotifiable) {
        foreach ($byNotifiable as $id => $byClass) {
            if ($id === $user->id) {
                foreach ($byClass as $sends) {
                    foreach ($sends as $send) {
                        $inApp += in_array('database', (array) ($send['channels'] ?? []), true) ? 1 : 0;
                    }
                }
            }
        }
    }
    expect($inApp)->toBeGreaterThan(0, 'NO-EMAIL (4): the in-app copy was not sent');
});

it('NO-EMAIL (5): HR resets a used account in the app without email; the new password signs in; audited', function () {
    Notification::fake();
    $target = $this->w->opsWorker->fresh();
    $target->forceFill(['last_login_at' => now()->subDay()])->save(); // a used account (no readable password for HR)
    expect($target->email)->not->toBeNull('setup: the account has an email');

    Sanctum::actingAs($this->w->hr->fresh());
    $r = $this->postJson("/api/v1/users/{$target->id}/temporary-password");
    expect($r->json('data.sent'))->not->toBeTrue('NO-EMAIL (5): HR was told a link was sent with mail off');

    $password = $r->json('data.temporary_password');
    if ($r->status() === 202) { // the in-app two-person path (H-01): the CEO or the Deputy approves
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->w->deputy->fresh());
        $password = $this->postJson('/api/v1/password-reset-requests/'.$r->json('data.id').'/approve')->assertOk()->json('data.temporary_password');
    }
    expect($password)->toBeString('NO-EMAIL (5): the reset did not complete in the app ('.$r->status().')');

    app('auth')->forgetGuards();
    $login = $this->postJson('/api/v1/auth/login', ['login' => $target->email, 'password' => $password]);
    expect($login->status())->toBe(200, 'NO-EMAIL (5): the new password does not sign in')
        ->and(DB::table('audit_logs')->where('subject_id', $target->id)->where('action', 'like', '%password%')->exists())->toBeTrue('NO-EMAIL (5): the reset is not audited')
        ->and(noMailSent())->toBe([]);
});

it('NO-EMAIL (6): a used ordinary account is reset through the two-person request; a sensitive account is refused in the app', function () {
    Notification::fake();
    $target = $this->w->opsWorker->fresh();
    $target->forceFill(['last_login_at' => now()->subDay()])->save();

    Sanctum::actingAs($this->w->hr->fresh());
    $r = $this->postJson("/api/v1/users/{$target->id}/temporary-password");
    expect($r->status())->toBe(202, 'NO-EMAIL (6): a used ordinary account is not reset through the two-person request ('.$r->status().')')
        ->and($r->json('data.temporary_password'))->toBeNull('NO-EMAIL (6): HR read a password without approval')
        ->and($r->json('data.sent'))->not->toBeTrue('NO-EMAIL (6): HR was told a link was sent');
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->deputy->fresh());
    expect($this->postJson('/api/v1/password-reset-requests/'.$r->json('data.id').'/approve')->assertOk()->json('data.temporary_password'))->toBeString();

    // A sensitive account (hr): refused in the app, by HR and by the CEO; no request, no password.
    $sensitive = $this->w->admin->fresh();
    $sensitive->forceFill(['last_login_at' => now()->subDay()])->save();
    $requests = DB::table('password_reset_requests')->count();
    foreach (['hr' => $this->w->hr, 'ceo' => $this->w->ceo] as $label => $actor) {
        app('auth')->forgetGuards();
        Sanctum::actingAs($actor->fresh());
        $r = $this->postJson("/api/v1/users/{$sensitive->id}/temporary-password");
        expect($r->status())->toBeIn([403, 422], "NO-EMAIL (6): {$label} reset a sensitive account in the app ({$r->status()})")
            ->and($r->json('data.temporary_password'))->toBeNull();
    }
    expect(DB::table('password_reset_requests')->count())->toBe($requests, 'NO-EMAIL (6): a reset request was created for a sensitive account')
        ->and(array_key_exists('identity:reset-password', Artisan::all()))->toBeTrue('NO-EMAIL (6): the server command identity:reset-password does not exist');
});
