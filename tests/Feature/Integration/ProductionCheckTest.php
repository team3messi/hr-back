<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/*
 * hr:production-check (security audit H-22 / P-B07 / G-20), beyond the security specs in
 * tests/Security/Complaints/H22DedicatedComplaintKeyTest.php.
 */
beforeEach(function () {
    $this->key = 'base64:'.base64_encode(random_bytes(32));
    config([
        'app.env' => 'production',
        'app.debug' => false,
        'mail.default' => 'smtp',
        'hr.complaints.key' => $this->key,
        'hr.complaints.key_file' => null,
        'filesystems.disks.local.serve' => false,
        'hr.auth.refresh_cookie.secure' => true, // RC-01
        'cors.allowed_origins' => ['https://hr.example.com'],
        'hr.frontend_url' => 'https://hr.example.com',
    ]);
    app()['env'] = 'production'; // BE-02: the check requires APP_ENV=production
    $this->files = [];
});

afterEach(function () {
    foreach ($this->files as $file) {
        @unlink($file);
    }
});

function writeKeyFile(string $dir, string $contents): string
{
    $path = $dir.'/hr-complaints-key-'.bin2hex(random_bytes(4));
    file_put_contents($path, $contents);

    return $path;
}

it('names APP_DEBUG and the local disk serving when they are on', function () {
    config(['app.debug' => true, 'filesystems.disks.local.serve' => true]);

    $this->artisan('hr:production-check')
        ->expectsOutputToContain('APP_DEBUG')
        ->expectsOutputToContain('disk local is served over HTTP')
        ->assertFailed();
});

it('refuses a complaints key that is not "base64:" + a 32-byte key, and never prints the key', function (string $key) {
    config(['hr.complaints.key' => $key]);

    expect(Artisan::call('hr:production-check'))->toBe(1)
        ->and(Artisan::output())->toContain('HR_COMPLAINTS_KEY')->not->toContain($key);
})->with(['short' => 'base64:'.base64_encode('too-short'), 'raw' => str_repeat('a', 32), 'bad base64' => 'base64:***']);

it('accepts a key file outside the app directory and refuses one inside it, unreadable, or holding APP_KEY', function () {
    config(['hr.complaints.key' => null]);

    config(['hr.complaints.key_file' => $this->files[] = writeKeyFile(sys_get_temp_dir(), $this->key."\n")]);
    $this->artisan('hr:production-check')->assertSuccessful();

    config(['hr.complaints.key_file' => $this->files[] = writeKeyFile(storage_path('framework'), $this->key)]);
    $this->artisan('hr:production-check')->expectsOutputToContain('outside the application directory')->assertFailed();

    config(['hr.complaints.key_file' => sys_get_temp_dir().'/does-not-exist-'.bin2hex(random_bytes(4))]);
    $this->artisan('hr:production-check')->expectsOutputToContain('HR_COMPLAINTS_KEY')->assertFailed();

    config(['hr.complaints.key_file' => $this->files[] = writeKeyFile(sys_get_temp_dir(), (string) config('app.key'))]);
    $this->artisan('hr:production-check')->expectsOutputToContain('differ from APP_KEY')->assertFailed();
});

it('passes a correct configuration', function () {
    $this->artisan('hr:production-check')->expectsOutputToContain('All production checks passed')->assertSuccessful();
});

it('refuses the public test complaints key from phpunit.xml, in any spelling, and never prints it', function (string $key) {
    config(['hr.complaints.key' => $key]);

    expect(Artisan::call('hr:production-check'))->toBe(1)
        ->and(Artisan::output())->toContain('HR_COMPLAINTS_KEY')->toContain('public test key')->not->toContain('Zf+xne50');
})->with([
    'as committed' => 'base64:Zf+xne50uv88uLDy87ndRHZ/+K9ZSCO7QvcLUdpzUjQ=',
    'without padding' => 'base64:Zf+xne50uv88uLDy87ndRHZ/+K9ZSCO7QvcLUdpzUjQ',
]);

it('refuses the public test complaints key in HR_COMPLAINTS_KEY_FILE too', function () {
    config(['hr.complaints.key' => null]);
    config(['hr.complaints.key_file' => $this->files[] = writeKeyFile(sys_get_temp_dir(), "base64:Zf+xne50uv88uLDy87ndRHZ/+K9ZSCO7QvcLUdpzUjQ=\n")]);

    $this->artisan('hr:production-check')->expectsOutputToContain('public test key')->assertFailed();
});

it('RC-01: names an http or wildcard origin, FRONTEND_URL and a non-Secure refresh cookie', function (array $config, string $expected) {
    config($config);

    $this->artisan('hr:production-check')->expectsOutputToContain($expected)->assertFailed();
})->with([
    'http origin' => [['cors.allowed_origins' => ['https://hr.example.com', 'http://hr.example.com']], 'http://hr.example.com'],
    'wildcard origin' => [['cors.allowed_origins' => ['*']], 'CORS_ALLOWED_ORIGINS'],
    'origin pattern' => [['cors.allowed_origins_patterns' => ['#^https?://.*$#']], 'allowed_origins_patterns'],
    'http frontend url' => [['hr.frontend_url' => 'http://hr.example.com'], 'CORS_ALLOWED_ORIGINS (FRONTEND_URL)'],
    'cookie not secure' => [['hr.auth.refresh_cookie.secure' => false], 'HR_REFRESH_COOKIE_SECURE'],
]);
