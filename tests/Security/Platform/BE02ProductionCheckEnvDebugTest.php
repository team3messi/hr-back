<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend-QA item BE-02; with H-22+ and docs/DEPLOYMENT.md go-live checklist; security review,
 * 2026-11-24). Specs first.
 * `php artisan hr:production-check` must FAIL (non-zero exit, a clear reason naming the env variable) when:
 *  (a) APP_DEBUG is on (even when everything else is production-like), and
 *  (b) APP_ENV is not exactly `production` (local, staging, testing, empty, or a near-miss such as `Production` or
 *      ` production`: Laravel's environment('production') is case- and space-sensitive, so the demo-seeder guards and
 *      other production-only behaviour would be off).
 * The two conditions are pinned separately: each case changes only one of them from the production baseline.
 * A production-like configuration still passes (baseline guard, same as H22DedicatedComplaintKeyTest's).
 * Contract note: APP_ENV is set both as the container environment ($app['env']) and as config('app.env').
 * (a) was already enforced (guard). (b) ACCEPTED 2026-11-24 (security review): untagged; bypass probes (production in
 * only one of config / container, trailing space, newline, upper-case container, null config) hold as guards.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

/** The production baseline, with $env as APP_ENV and $overrides on top. */
function be02Configure(string $env, array $overrides = []): void
{
    config([
        'app.debug' => false,
        'app.env' => $env,
        'mail.default' => 'smtp',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)),
        'filesystems.disks.local.serve' => false, 'hr.auth.refresh_cookie.secure' => true, 'cors.allowed_origins' => ['https://hr.example.com'], 'hr.frontend_url' => 'https://hr.example.com',
        ...$overrides,
    ]);
    app()['env'] = $env;
    DB::table('users')->update(['password' => Hash::make('Str0ng-'.bin2hex(random_bytes(8)))]);
}

it('BE-02 guard: a production-like configuration passes', function () {
    be02Configure('production');

    $this->artisan('hr:production-check')->assertSuccessful();
});

it('BE-02 (a): APP_DEBUG on fails the check and names APP_DEBUG', function () {
    be02Configure('production', ['app.debug' => true]); // config/app.php casts APP_DEBUG to bool

    $this->artisan('hr:production-check')->expectsOutputToContain('APP_DEBUG')->assertFailed();
});

it('BE-02 (b): APP_ENV other than production fails the check and names APP_ENV', function (string $env) {
    be02Configure($env);

    $this->artisan('hr:production-check')->expectsOutputToContain('APP_ENV')->assertFailed();
})->with(['local', 'staging', 'testing', 'empty' => [''], 'Production', 'PRODUCTION', 'leading space' => [' production'], 'prod']);

it('BE-02 bypass: production in only ONE of config(app.env) and the container env still fails', function (string $config, string $container) {
    be02Configure('production');
    config(['app.env' => $config]);
    app()['env'] = $container;

    $this->artisan('hr:production-check')->expectsOutputToContain('APP_ENV')->assertFailed();
})->with([
    'config only' => ['production', 'testing'],
    'container only' => ['testing', 'production'],
    'trailing space in config' => ['production ', 'production'],
    'newline in config' => ["production\n", 'production'],
    'container upper case' => ['production', 'Production'],
]);

it('BE-02 bypass: a missing (null) config(app.env) fails', function () {
    be02Configure('production');
    config(['app.env' => null]);

    $this->artisan('hr:production-check')->expectsOutputToContain('APP_ENV')->assertFailed();
});
