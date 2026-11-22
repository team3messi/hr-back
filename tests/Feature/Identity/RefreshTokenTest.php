<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RefreshCookie;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Symfony\Component\HttpFoundation\Cookie;

const W1_COOKIE = 'hr_refresh_token';

/** Logs in through the API; returns the access token and the plain refresh-cookie value. */
function w1Session(string $login = 'ali@company.test', string $password = 'password1'): array
{
    app('auth')->forgetGuards();
    $response = test()->withoutToken()->postJson('/api/v1/auth/login', ['login' => $login, 'password' => $password])->assertOk();

    return ['access' => $response->json('data.token'), 'refresh' => w1Cookie($response)->getValue()];
}

function w1Cookie(TestResponse $response): Cookie
{
    $cookie = $response->getCookie(W1_COOKIE, decrypt: false);
    expect($cookie)->not->toBeNull();

    return $cookie;
}

function w1Refresh(?string $refreshToken): TestResponse
{
    app('auth')->forgetGuards();
    $test = test()->withoutToken()->withCredentials()->withUnencryptedCookie(W1_COOKIE, $refreshToken ?? '');

    return $test->postJson('/api/v1/auth/refresh');
}

function w1Me(string $accessToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($accessToken)->getJson('/api/v1/auth/me');
}

function w1AssertCookieCleared(TestResponse $response): void
{
    $cookie = w1Cookie($response);
    expect($cookie->getValue())->toBe('')->and($cookie->isCleared())->toBeTrue()->and($cookie->getPath())->toBe('/api/v1/auth');
}

beforeEach(function () {
    $this->freezeSecond();
    $this->user = User::factory()->create(['email' => 'ali@company.test']);
});

it('sets the refresh cookie on login with the agreed attributes and stores only its hash', function () {
    $response = $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_in', 900)
        ->assertJsonMissingPath('data.refresh_token');

    $cookie = w1Cookie($response);

    expect($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getSameSite())->toBe(Cookie::SAMESITE_STRICT)
        ->and($cookie->getPath())->toBe('/api/v1/auth')
        ->and($cookie->getDomain())->toBeNull()
        ->and($cookie->getExpiresTime())->toBe(now()->addDays(30)->getTimestamp())
        ->and(strlen($cookie->getValue()))->toBeGreaterThanOrEqual(64);

    $stored = RefreshToken::query()->sole();
    expect($stored->token_hash)->toBe(hash('sha256', $cookie->getValue()))
        ->and($stored->user_id)->toBe($this->user->id)
        ->and(RefreshToken::query()->where('token_hash', $cookie->getValue())->exists())->toBeFalse()
        ->and($this->user->tokens()->sole()->name)->toBe('access:'.$stored->family_id);
});

it('starts a new refresh family on every login', function () {
    w1Session();
    w1Session();

    expect(RefreshToken::query()->distinct()->count('family_id'))->toBe(2);
});

it('expires the access token after 15 minutes', function () {
    $session = w1Session();

    $this->travel(14)->minutes();
    w1Me($session['access'])->assertOk();

    $this->travel(2)->minutes();
    w1Me($session['access'])->assertUnauthorized();
});

it('rotates the refresh token: returns a new access token and cookie in the same family', function () {
    $session = w1Session();
    $this->travel(20)->minutes();

    $response = w1Refresh($session['refresh'])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_in', 900)
        ->assertJsonPath('data.user.id', $this->user->id);

    $newCookie = w1Cookie($response);
    expect($newCookie->getValue())->not->toBe($session['refresh'])
        ->and($newCookie->isHttpOnly())->toBeTrue()
        ->and(RefreshToken::query()->distinct()->count('family_id'))->toBe(1)
        ->and(RefreshToken::query()->where('token_hash', hash('sha256', $session['refresh']))->sole()->rotated_at)->not->toBeNull();

    w1Me($response->json('data.token'))->assertOk();
    w1Refresh($newCookie->getValue())->assertOk();
});

it('treats re-use of a rotated refresh token as theft: revokes the whole family, clears the cookie, audits', function () {
    $session = w1Session();
    $second = w1Refresh($session['refresh'])->assertOk();
    $third = w1Refresh(w1Cookie($second)->getValue())->assertOk();
    $this->travel(31)->seconds(); // past the 30-second grace window

    $reuse = w1Refresh($session['refresh'])->assertUnauthorized()
        ->assertJsonPath('message', __('identity.refresh_invalid'));
    w1AssertCookieCleared($reuse);

    // The latest legitimate refresh token and every ACCESS token of the family stop working too.
    w1Refresh(w1Cookie($third)->getValue())->assertUnauthorized();
    w1Me($third->json('data.token'))->assertUnauthorized();
    w1Me($second->json('data.token'))->assertUnauthorized();
    w1Me($session['access'])->assertUnauthorized();

    $entry = AuditLog::query()->where('action', AuditAction::LoginFailed)->sole();
    expect($entry->subject_id)->toBe($this->user->id)
        ->and($entry->meta['reason'])->toBe('refresh_token_reuse')
        ->and($this->user->tokens()->count())->toBe(0);
});

it('does not touch other sessions of the user on re-use detection', function () {
    $stolen = w1Session();
    $other = w1Session();
    w1Refresh($stolen['refresh'])->assertOk();
    $this->travel(31)->seconds();

    w1Refresh($stolen['refresh'])->assertUnauthorized();
    expect(AuditLog::query()->where('action', AuditAction::LoginFailed)->count())->toBe(1);

    w1Me($other['access'])->assertOk();
    w1Refresh($other['refresh'])->assertOk();
});

it('treats re-use within the 30-second grace window as a lost race (two tabs): 401 only, nothing revoked', function () {
    $session = w1Session();
    $winner = w1Refresh($session['refresh'])->assertOk();

    $this->travel(29)->seconds();
    $loser = w1Refresh($session['refresh'])->assertUnauthorized();

    // The cookie is NOT deleted (the browser already holds the winner's), nothing is revoked or audited.
    expect($loser->getCookie(W1_COOKIE, decrypt: false))->toBeNull()
        ->and(AuditLog::query()->where('action', AuditAction::LoginFailed)->exists())->toBeFalse()
        ->and(RefreshToken::query()->whereNotNull('revoked_at')->exists())->toBeFalse();

    w1Me($winner->json('data.token'))->assertOk();
    w1Refresh(w1Cookie($winner)->getValue())->assertOk();
});

it('ends the grace window at exactly 30 seconds', function () {
    $session = w1Session();
    $winner = w1Refresh($session['refresh'])->assertOk();

    $this->travel(30)->seconds();
    w1AssertCookieCleared(w1Refresh($session['refresh'])->assertUnauthorized());

    w1Refresh(w1Cookie($winner)->getValue())->assertUnauthorized();
});

it('honours the configured grace window', function () {
    config(['hr.auth.refresh_reuse_grace_seconds' => 5]);
    $session = w1Session();
    w1Refresh($session['refresh'])->assertOk();

    $this->travel(6)->seconds();
    w1Refresh($session['refresh'])->assertUnauthorized();

    expect(AuditLog::query()->where('action', AuditAction::LoginFailed)->sole()->meta['reason'])->toBe('refresh_token_reuse');
});

it('keeps the session alive while refreshed within 30 days and ends it after 30 days without use', function () {
    $session = w1Session();

    $this->travel(29)->days();
    $next = w1Cookie(w1Refresh($session['refresh'])->assertOk())->getValue();

    $this->travel(29)->days();
    $next = w1Cookie(w1Refresh($next)->assertOk())->getValue();

    $this->travel(30)->days();
    w1AssertCookieCleared(w1Refresh($next)->assertUnauthorized());
});

it('accepts a refresh one second before 30 days of inactivity', function () {
    $session = w1Session();

    $this->travel(30)->days();
    $this->travel(-1)->seconds();

    w1Refresh($session['refresh'])->assertOk();
});

it('returns 401 and clears the cookie when the cookie is missing or unknown', function (?string $value) {
    w1AssertCookieCleared(w1Refresh($value)->assertUnauthorized());
})->with(['missing' => [null], 'unknown' => ['not-a-real-refresh-token']]);

it('refuses to refresh a disabled account', function () {
    $session = w1Session();
    $this->user->update(['is_active' => false]);

    w1Refresh($session['refresh'])->assertUnauthorized();
});

it('refuses to refresh for a terminated employee', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $employee = Employee::factory()->create(['employee_number' => 'E7777']);
    User::factory()->forEmployee($employee)->create();
    $session = w1Session('E7777');

    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));
    $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => now()->toDateString(), 'termination_reason' => 'Resigned'])
        ->assertOk();

    w1Refresh($session['refresh'])->assertUnauthorized();
    w1Me($session['access'])->assertUnauthorized();
});

it('lets a user with a temporary password refresh', function () {
    $this->user->update(['must_change_password' => true]);
    $session = w1Session();

    w1Refresh($session['refresh'])->assertOk()->assertJsonPath('data.user.must_change_password', true);
});

it('logout revokes this session, clears the cookie and leaves other devices logged in', function () {
    $device = w1Session();
    $other = w1Session();

    app('auth')->forgetGuards();
    $response = $this->withToken($device['access'])->withCredentials()->withUnencryptedCookie(W1_COOKIE, $device['refresh'])
        ->postJson('/api/v1/auth/logout')->assertOk();
    w1AssertCookieCleared($response);

    w1Refresh($device['refresh'])->assertUnauthorized();
    w1Me($device['access'])->assertUnauthorized();
    w1Me($other['access'])->assertOk();
    w1Refresh($other['refresh'])->assertOk();

    // A revoked (not rotated) token is simply refused: it is not reported as re-use.
    expect(AuditLog::query()->where('action', AuditAction::LoginFailed)->exists())->toBeFalse();
});

it('logout revokes the refresh family of the access token even without the cookie', function () {
    $device = w1Session();

    app('auth')->forgetGuards();
    $this->withToken($device['access'])->postJson('/api/v1/auth/logout')->assertOk();

    w1Refresh($device['refresh'])->assertUnauthorized();
});

it('logout works with only the refresh cookie (expired access token)', function () {
    $device = w1Session();
    $other = w1Session();
    $this->travel(16)->minutes();

    app('auth')->forgetGuards();
    $response = $this->withToken($device['access'])->withCredentials()->withUnencryptedCookie(W1_COOKIE, $device['refresh'])
        ->postJson('/api/v1/auth/logout')->assertOk();
    w1AssertCookieCleared($response);

    w1Refresh($device['refresh'])->assertUnauthorized();
    w1Refresh($other['refresh'])->assertOk();
    expect(AuditLog::query()->where('action', AuditAction::Logout)->sole()->actor_user_id)->toBe($this->user->id);
});

it('logout without a Bearer token revokes the access tokens of the cookie family', function () {
    $device = w1Session();

    app('auth')->forgetGuards();
    $this->withoutToken()->withCredentials()->withUnencryptedCookie(W1_COOKIE, $device['refresh'])
        ->postJson('/api/v1/auth/logout')->assertOk();

    w1Me($device['access'])->assertUnauthorized();
});

it('logout returns 401 without a Bearer token and without a known cookie', function (?string $cookie) {
    app('auth')->forgetGuards();
    $test = $this->withoutToken()->withCredentials();

    if ($cookie !== null) {
        $test->withUnencryptedCookie(W1_COOKIE, $cookie);
    }

    w1AssertCookieCleared($test->postJson('/api/v1/auth/logout')->assertUnauthorized());
})->with(['no cookie' => [null], 'unknown cookie' => ['not-a-real-refresh-token']]);

it('logout-all revokes every session and clears the cookie', function () {
    $device = w1Session();
    $other = w1Session();

    app('auth')->forgetGuards();
    w1AssertCookieCleared($this->withToken($device['access'])->postJson('/api/v1/auth/logout-all')->assertOk());

    w1Refresh($device['refresh'])->assertUnauthorized();
    w1Refresh($other['refresh'])->assertUnauthorized();
    w1Me($other['access'])->assertUnauthorized();
});

it('change-password replaces the session of this device with a new one and kills every other session', function () {
    $current = w1Session();
    $other = w1Session();

    app('auth')->forgetGuards();
    $response = $this->withToken($current['access'])->withCredentials()->withUnencryptedCookie(W1_COOKIE, $current['refresh'])
        ->postJson('/api/v1/auth/change-password', [
            'current_password' => 'password1', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
        ])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_in', 900)
        ->assertJsonPath('data.user.must_change_password', false);

    $newCookie = w1Cookie($response);
    expect($newCookie->isHttpOnly())->toBeTrue()->and($newCookie->getValue())->not->toBe($current['refresh']);

    // This device's old credentials die too (a stolen copy of its cookie is useless)...
    w1Me($current['access'])->assertUnauthorized();
    w1Refresh($current['refresh'])->assertUnauthorized();
    // ...every other family dies...
    w1Me($other['access'])->assertUnauthorized();
    w1Refresh($other['refresh'])->assertUnauthorized();
    // ...and the new session works.
    w1Me($response->json('data.token'))->assertOk();
    w1Refresh($newCookie->getValue())->assertOk();
});

it('reset-password kills every session', function () {
    $session = w1Session();
    $token = Password::broker()->createToken($this->user);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'email' => 'ali@company.test', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
    ])->assertOk();

    w1Refresh($session['refresh'])->assertUnauthorized();
    w1Me($session['access'])->assertUnauthorized();
});

it('asking a reset for a used account only emails a link (H-01): its sessions end when the link is used', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $session = w1Session(); // the account has logged in
    $admin = tap(User::factory()->create())->assignRole('system_admin');

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/users/{$this->user->id}/temporary-password")->assertOk()->assertExactJson(['data' => ['view' => 'link_sent', 'sent' => true]]);
    Notification::assertSentTo($this->user, ResetPassword::class);

    app('auth')->forgetGuards();
    w1Refresh($session['refresh'])->assertOk(); // nobody but the holder can end them (via the link)
});

it('only accepts SameSite strict or lax for the refresh cookie', function (string $sameSite, ?string $expected) {
    config(['hr.auth.refresh_cookie.same_site' => $sameSite]);

    if ($expected === null) {
        expect(fn () => app(RefreshCookie::class)->make('x'))->toThrow(InvalidArgumentException::class);
    } else {
        expect(app(RefreshCookie::class)->make('x')->getSameSite())->toBe($expected);
    }
})->with([
    'strict' => ['strict', Cookie::SAMESITE_STRICT],
    'lax' => ['Lax', Cookie::SAMESITE_LAX],
    'none' => ['none', null],
    'empty' => ['', null],
]);

it('throttles the refresh endpoint to 30 requests a minute per IP', function () {
    foreach (range(1, 30) as $ignored) {
        w1Refresh('nope')->assertUnauthorized();
    }

    w1Refresh('nope')->assertTooManyRequests();
});
