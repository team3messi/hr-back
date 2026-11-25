<?php

declare(strict_types=1);

/*
 * BYPASS PROBES (re-verification of H-22+ / P-B07 / G-20: hr:production-check). Target area: tests/Security/Complaints/.
 * Command reviewed: src/Modules/Shared/Console/ProductionCheckCommand.php.
 * (1) :25 only refuses mail.default ∈ {log, array} by NAME. MAIL_MAILER=failover is accepted although
 * config/mail.php:82-89 makes it smtp → log: whenever SMTP is down, reset links land in laravel.log (P-B07).
 * (2) :76 compares the key STRINGS with APP_KEY. The same 32 raw bytes written without the base64 '=' padding
 * (PHP strict base64_decode accepts it) pass the check, and ComplaintCrypt.php:52 accepts it too: complaints are
 * then encrypted with APP_KEY's bytes (H-22 defeated).
 * (3) :28 only checks disks.local.serve. Any other local disk with serve=true over the same root
 * (storage/app/private) serves the complaint files just the same (G-20).
 * Safe: each configuration fails the check (non-zero exit).
 */

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    config([
        'app.debug' => false, 'mail.default' => 'smtp', 'filesystems.disks.local.serve' => false, 'hr.auth.refresh_cookie.secure' => true, 'cors.allowed_origins' => ['https://hr.example.com'], 'hr.frontend_url' => 'https://hr.example.com',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)), 'hr.complaints.key_file' => null,
    ]);
    $this->app['env'] = 'production';
    config(['app.env' => 'production']); // BE-02 setup re-alignment (2026-11-24): the check also reads config('app.env')
});

it('P-B07 bypass: the production check refuses a mailer that falls back to log', function () {
    config(['mail.default' => 'failover', 'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']]]);

    $this->artisan('hr:production-check')->assertFailed();
});

it('H-22 bypass: the production check refuses a complaints key with the same bytes as APP_KEY', function () {
    $appKey = 'base64:'.base64_encode(random_bytes(32)); // 44 chars, ends with one '='
    config(['app.key' => $appKey, 'hr.complaints.key' => rtrim($appKey, '=')]);
    expect(base64_decode(substr(rtrim($appKey, '='), 7), true))->toBe(base64_decode(substr($appKey, 7), true)); // same raw key

    $this->artisan('hr:production-check')->assertFailed();
});

it('G-20 bypass: the production check refuses any served disk over the private root', function () {
    config(['filesystems.disks.private_served' => [
        'driver' => 'local', 'root' => storage_path('app/private'), 'serve' => true, 'throw' => false,
    ]]);

    $this->artisan('hr:production-check')->assertFailed();
});
