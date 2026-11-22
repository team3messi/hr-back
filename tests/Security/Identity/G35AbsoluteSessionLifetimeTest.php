<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, Low). Target: tests/Security/Identity/. G-35 (Low): there is no absolute session
 * lifetime. RefreshSession only checks inactivity (`hr.auth.refresh_inactivity_days`, 30): a refresh family that keeps
 * refreshing (a stolen cookie replayed every few days by a script) never expires and never forces a new password login.
 * SAFE behaviour: a refresh family has an absolute lifetime counted from the LOGIN that started it; past it,
 * POST /auth/refresh answers 401 (the user logs in again with the password), however often the family refreshed.
 * Owner decision: exactly 90 days from the password login (config hr.auth.refresh_absolute_days, env
 * HR_REFRESH_ABSOLUTE_DAYS, default 90; the family start is copied on rotation). Pinned: day 89 refreshes, day 90 + 1 min
 * is refused (401).
 * Tagged test FAILS today: every refresh up to day 100 (and beyond) answers 200.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Models\User;

const G35_COOKIE = 'hr_refresh_token';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    User::factory()->create(['email' => 'g35@company.test']);
});

function g35CookieValue(TestResponse $response): string
{
    $cookie = $response->getCookie(G35_COOKIE, decrypt: false);
    expect($cookie)->not->toBeNull('setup: no refresh cookie');

    return $cookie->getValue();
}

function g35Refresh(string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withoutToken()->withCredentials()->withUnencryptedCookie(G35_COOKIE, $token)->postJson('/api/v1/auth/refresh');
}

it('G-35: a refresh family ends exactly 90 days after the password login (owner decision), however often it refreshes', function () {
    expect(config('hr.auth.refresh_absolute_days'))->toBe(90, 'G-35: hr.auth.refresh_absolute_days is not 90 by default');
    app('auth')->forgetGuards();
    $start = now()->toImmutable();
    $token = g35CookieValue($this->withoutToken()->postJson('/api/v1/auth/login', ['login' => 'g35@company.test', 'password' => 'password1'])->assertOk());

    foreach ([10, 20, 30, 40, 50, 60, 70, 80, 89] as $day) { // inside the 30-day inactivity window every time
        $this->travelTo($start->addDays($day));
        $r = g35Refresh($token);
        expect($r->status())->toBe(200, "G-35: the refresh at day {$day} (before 90) was refused");
        $token = g35CookieValue($r);
    }

    $this->travelTo($start->addDays(90)->addMinute());
    expect(g35Refresh($token)->status())->toBe(401, 'G-35: the session was still refreshed after 90 days (no absolute lifetime)');
});

it('G-35 guard: a session refreshed within its first days keeps working', function () {
    app('auth')->forgetGuards();
    $token = g35CookieValue($this->withoutToken()->postJson('/api/v1/auth/login', ['login' => 'g35@company.test', 'password' => 'password1'])->assertOk());

    $this->travelTo(now()->addDays(5));
    g35Refresh($token)->assertOk();
});
