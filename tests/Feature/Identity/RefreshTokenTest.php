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
function loginSession(string $login = 'ali@company.test', string $password = 'password1'): array
{
    app('auth')->forgetGuards();
    $response = test()->withoutToken()->postJson('/api/v1/auth/login', ['login' => $login, 'password' => $password])->assertOk();

    return ['access' => $response->json('data.token'), 'refresh' => refreshCookieOf($response)->getValue()];
}

function refreshCookieOf(TestResponse $response): Cookie
{
    $cookie = $response->getCookie(W1_COOKIE, decrypt: false);
    expect($cookie)->not->toBeNull();

    return $cookie;
}

function refreshWithToken(?string $refreshToken): TestResponse
{
    app('auth')->forgetGuards();
    $test = test()->withoutToken()->withCredentials()->withUnencryptedCookie(W1_COOKIE, $refreshToken ?? '');

    return $test->postJson('/api/v1/auth/refresh');
}

function meWithAccessToken(string $accessToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($accessToken)->getJson('/api/v1/auth/me');
}

function assertRefreshCookieCleared(TestResponse $response): void
{
    $cookie = refreshCookieOf($response);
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

    $cookie = refreshCookieOf($response);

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
    loginSession();
    loginSession();

    expect(RefreshToken::query()->distinct()->count('family_id'))->toBe(2);
});

it('expires the access token after 15 minutes', function () {
    $session = loginSession();

    $this->travel(14)->minutes();
    meWithAccessToken($session['access'])->assertOk();

    $this->travel(2)->minutes();
    meWithAccessToken($session['access'])->assertUnauthorized();
});

it('rotates the refresh token: returns a new access token and cookie in the same family', function () {
    $session = loginSession();
    $this->travel(20)->minutes();

    $response = refreshWithToken($session['refresh'])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_in', 900)
        ->assertJsonPath('data.user.id', $this->user->id);

    $newCookie = refreshCookieOf($response);
    expect($newCookie->getValue())->not->toBe($session['refresh'])
        ->and($newCookie->isHttpOnly())->toBeTrue()
        ->and(RefreshToken::query()->distinct()->count('family_id'))->toBe(1)
        ->and(RefreshToken::query()->where('token_hash', hash('sha256', $session['refresh']))->sole()->rotated_at)->not->toBeNull();

    meWithAccessToken($response->json('data.token'))->assertOk();
    refreshWithToken($newCookie->getValue())->assertOk();
});

it('treats re-use of a rotated refresh token as theft: revokes the whole family, clears the cookie, audits', function () {
    $session = loginSession();
    $second = refreshWithToken($session['refresh'])->assertOk();
    $third = refreshWithToken(refreshCookieOf($second)->getValue())->assertOk();
    $this->travel(31)->seconds(); // past the 30-second grace window

    $reuse = refreshWithToken($session['refresh'])->assertUnauthorized()
        ->assertJsonPath('message', __('identity.refresh_invalid'));
    assertRefreshCookieCleared($reuse);

    // The latest legitimate refresh token and every ACCESS token of the family stop working too.
    refreshWithToken(refreshCookieOf($third)->getValue())->assertUnauthorized();
    meWithAccessToken($third->json('data.token'))->assertUnauthorized();
    meWithAccessToken($second->json('data.token'))->assertUnauthorized();
    meWithAccessToken($session['access'])->assertUnauthorized();

    $entry = AuditLog::query()->where('action', AuditAction::LoginFailed)->sole();
    expect($entry->subject_id)->toBe($this->user->id)
        ->and($entry->meta['reason'])->toBe('refresh_token_reuse')
        ->and($this->user->tokens()->count())->toBe(0);
});

it('does not touch other sessions of the user on re-use detection', function () {
    $stolen = loginSession();
    $other = loginSession();
    refreshWithToken($stolen['refresh'])->assertOk();
    $this->travel(31)->seconds();

    refreshWithToken($stolen['refresh'])->assertUnauthorized();
    expect(AuditLog::query()->where('action', AuditAction::LoginFailed)->count())->toBe(1);

    meWithAccessToken($other['access'])->assertOk();
    refreshWithToken($other['refresh'])->assertOk();
});

it('treats re-use within the 30-second grace window as a lost race (two tabs): 401 only, nothing revoked', function () {
    $session = loginSession();
    $winner = refreshWithToken($session['refresh'])->assertOk();

    $this->travel(29)->seconds();
    $loser = refreshWithToken($session['refresh'])->assertUnauthorized();

    // The cookie is NOT deleted (the browser already holds the winner's), nothing is revoked or audited.
    expect($loser->getCookie(W1_COOKIE, decrypt: false))->toBeNull()
        ->and(AuditLog::query()->where('action', AuditAction::LoginFailed)->exists())->toBeFalse()
        ->and(RefreshToken::query()->whereNotNull('revoked_at')->exists())->toBeFalse();

    meWithAccessToken($winner->json('data.token'))->assertOk();
    refreshWithToken(refreshCookieOf($winner)->getValue())->assertOk();
});

it('ends the grace window at exactly 30 seconds', function () {
    $session = loginSession();
    $winner = refreshWithToken($session['refresh'])->assertOk();

    $this->travel(30)->seconds();
    assertRefreshCookieCleared(refreshWithToken($session['refresh'])->assertUnauthorized());

    refreshWithToken(refreshCookieOf($winner)->getValue())->assertUnauthorized();
});

it('honours the configured grace window', function () {
    config(['hr.auth.refresh_reuse_grace_seconds' => 5]);
    $session = loginSession();
    refreshWithToken($session['refresh'])->assertOk();

    $this->travel(6)->seconds();
    refreshWithToken($session['refresh'])->assertUnauthorized();

    expect(AuditLog::query()->where('action', AuditAction::LoginFailed)->sole()->meta['reason'])->toBe('refresh_token_reuse');
});

it('keeps the session alive while refreshed within 30 days and ends it after 30 days without use', function () {
    $session = loginSession();

    $this->travel(29)->days();
    $next = refreshCookieOf(refreshWithToken($session['refresh'])->assertOk())->getValue();

    $this->travel(29)->days();
    $next = refreshCookieOf(refreshWithToken($next)->assertOk())->getValue();

    $this->travel(30)->days();
    assertRefreshCookieCleared(refreshWithToken($next)->assertUnauthorized());
});

it('accepts a refresh one second before 30 days of inactivity', function () {
    $session = loginSession();

    $this->travel(30)->days();
    $this->travel(-1)->seconds();

    refreshWithToken($session['refresh'])->assertOk();
});

it('returns 401 and clears the cookie when the cookie is missing or unknown', function (?string $value) {
    assertRefreshCookieCleared(refreshWithToken($value)->assertUnauthorized());
})->with(['missing' => [null], 'unknown' => ['not-a-real-refresh-token']]);

it('refuses to refresh a disabled account', function () {
    $session = loginSession();
    $this->user->update(['is_active' => false]);

    refreshWithToken($session['refresh'])->assertUnauthorized();
});

it('refuses to refresh for a terminated employee', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $employee = Employee::factory()->create(['employee_number' => 'E7777']);
    User::factory()->forEmployee($employee)->create();
    $session = loginSession('E7777');

    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));
    $this->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => now()->toDateString(), 'termination_reason' => 'Resigned'])
        ->assertOk();

    refreshWithToken($session['refresh'])->assertUnauthorized();
    meWithAccessToken($session['access'])->assertUnauthorized();
});

it('lets a user with a temporary password refresh', function () {
    $this->user->update(['must_change_password' => true]);
    $session = loginSession();

    refreshWithToken($session['refresh'])->assertOk()->assertJsonPath('data.user.must_change_password', false); // V36: always false
});

it('logout revokes this session, clears the cookie and leaves other devices logged in', function () {
    $device = loginSession();
    $other = loginSession();

    app('auth')->forgetGuards();
    $response = $this->withToken($device['access'])->withCredentials()->withUnencryptedCookie(W1_COOKIE, $device['refresh'])
        ->postJson('/api/v1/auth/logout')->assertOk();
    assertRefreshCookieCleared($response);

    refreshWithToken($device['refresh'])->assertUnauthorized();
    meWithAccessToken($device['access'])->assertUnauthorized();
    meWithAccessToken($other['access'])->assertOk();
    refreshWithToken($other['refresh'])->assertOk();

    // A revoked (not rotated) token is simply refused: it is not reported as re-use.
    expect(AuditLog::query()->where('action', AuditAction::LoginFailed)->exists())->toBeFalse();
});

it('logout revokes the refresh family of the access token even without the cookie', function () {
    $device = loginSession();

    app('auth')->forgetGuards();
    $this->withToken($device['access'])->postJson('/api/v1/auth/logout')->assertOk();

    refreshWithToken($device['refresh'])->assertUnauthorized();
});

it('logout works with only the refresh cookie (expired access token)', function () {
    $device = loginSession();
    $other = loginSession();
    $this->travel(16)->minutes();

    app('auth')->forgetGuards();
    $response = $this->withToken($device['access'])->withCredentials()->withUnencryptedCookie(W1_COOKIE, $device['refresh'])
        ->postJson('/api/v1/auth/logout')->assertOk();
    assertRefreshCookieCleared($response);

    refreshWithToken($device['refresh'])->assertUnauthorized();
    refreshWithToken($other['refresh'])->assertOk();
    expect(AuditLog::query()->where('action', AuditAction::Logout)->sole()->actor_user_id)->toBe($this->user->id);
});

it('logout without a Bearer token revokes the access tokens of the cookie family', function () {
    $device = loginSession();

    app('auth')->forgetGuards();
    $this->withoutToken()->withCredentials()->withUnencryptedCookie(W1_COOKIE, $device['refresh'])
        ->postJson('/api/v1/auth/logout')->assertOk();

    meWithAccessToken($device['access'])->assertUnauthorized();
});

it('logout returns 401 without a Bearer token and without a known cookie', function (?string $cookie) {
    app('auth')->forgetGuards();
    $test = $this->withoutToken()->withCredentials();

    if ($cookie !== null) {
        $test->withUnencryptedCookie(W1_COOKIE, $cookie);
    }

    assertRefreshCookieCleared($test->postJson('/api/v1/auth/logout')->assertUnauthorized());
})->with(['no cookie' => [null], 'unknown cookie' => ['not-a-real-refresh-token']]);

it('logout-all revokes every session and clears the cookie', function () {
    $device = loginSession();
    $other = loginSession();

    app('auth')->forgetGuards();
    assertRefreshCookieCleared($this->withToken($device['access'])->postJson('/api/v1/auth/logout-all')->assertOk());

    refreshWithToken($device['refresh'])->assertUnauthorized();
    refreshWithToken($other['refresh'])->assertUnauthorized();
    meWithAccessToken($other['access'])->assertUnauthorized();
});

it('change-password replaces the session of this device with a new one and kills every other session', function () {
    $current = loginSession();
    $other = loginSession();

    app('auth')->forgetGuards();
    $response = $this->withToken($current['access'])->withCredentials()->withUnencryptedCookie(W1_COOKIE, $current['refresh'])
        ->postJson('/api/v1/auth/change-password', [
            'current_password' => 'password1', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
        ])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_in', 900)
        ->assertJsonPath('data.user.must_change_password', false);

    $newCookie = refreshCookieOf($response);
    expect($newCookie->isHttpOnly())->toBeTrue()->and($newCookie->getValue())->not->toBe($current['refresh']);

    // This device's old credentials die too (a stolen copy of its cookie is useless)...
    meWithAccessToken($current['access'])->assertUnauthorized();
    refreshWithToken($current['refresh'])->assertUnauthorized();
    // ...every other family dies...
    meWithAccessToken($other['access'])->assertUnauthorized();
    refreshWithToken($other['refresh'])->assertUnauthorized();
    // ...and the new session works.
    meWithAccessToken($response->json('data.token'))->assertOk();
    refreshWithToken($newCookie->getValue())->assertOk();
});

it('reset-password kills every session', function () {
    $session = loginSession();
    $token = Password::broker()->createToken($this->user);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'email' => 'ali@company.test', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
    ])->assertOk();

    refreshWithToken($session['refresh'])->assertUnauthorized();
    meWithAccessToken($session['access'])->assertUnauthorized();
});

it('asking a reset for a used account only emails a link (H-01): its sessions end when the link is used', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $session = loginSession(); // the account has logged in
    $admin = tap(User::factory()->create())->assignRole('system_admin');

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/users/{$this->user->id}/temporary-password")->assertOk()->assertExactJson(['data' => ['view' => 'link_sent', 'sent' => true]]);
    Notification::assertSentTo($this->user, ResetPassword::class);

    app('auth')->forgetGuards();
    refreshWithToken($session['refresh'])->assertOk(); // nobody but the holder can end them (via the link)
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
        refreshWithToken('nope')->assertUnauthorized();
    }

    refreshWithToken('nope')->assertTooManyRequests();
});
