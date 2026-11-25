<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Modules\Identity\Models\User;
use Modules\Shared\Console\ProductionCheckCommand;

/*
 * hr:production-check, step 2 (demo material removed): ONE generic check. An ACTIVE account in ANY email domain whose
 * password is on the documented KNOWN_DEFAULT_PASSWORDS list fails the check; the output names the account by email and
 * never prints the password. No demo domain or demo seeder check remains.
 */
beforeEach(function () {
    config([
        'app.env' => 'production',
        'app.debug' => false,
        'mail.default' => 'smtp',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)),
        'hr.complaints.key_file' => null,
        'filesystems.disks.local.serve' => false,
        'hr.auth.refresh_cookie.secure' => true, // RC-01
        'cors.allowed_origins' => ['https://hr.example.com'],
        'hr.frontend_url' => 'https://hr.example.com',
    ]);
    app()['env'] = 'production';
});

it('fails for an active account in any domain that signs in with a known default password, never printing it', function (string $password) {
    User::factory()->create(['email' => 'boss@real-company.iq', 'password' => $password, 'is_active' => true]);

    expect(Artisan::call('hr:production-check'))->toBe(1);
    $line = collect(explode("\n", Artisan::output()))->first(fn (string $l): bool => str_contains($l, 'FAIL DEFAULT_PASSWORDS'));

    expect($line)->toBeString()->toContain('boss@real-company.iq')
        ->and(str_replace(['known default password', 'KNOWN_DEFAULT_PASSWORDS'], '', (string) $line))->not->toContain($password);
})->with(['password1', 'password', '12345678', 'secret', 'admin']);

it('passes when every active account has its own password, and ignores disabled accounts with a default one', function () {
    User::factory()->create(['email' => 'a@real-company.iq', 'password' => 'Unique-Pass-93!x', 'is_active' => true]);
    User::factory()->create(['email' => 'old@real-company.iq', 'password' => 'password1', 'is_active' => false]);

    $this->artisan('hr:production-check')->expectsOutputToContain('All production checks passed')->assertSuccessful();
});

it('no longer flags an email domain by itself, and documents its list', function () {
    User::factory()->create(['email' => 'someone@demo.test', 'password' => 'Unique-Pass-93!x', 'is_active' => true]);

    $this->artisan('hr:production-check')->assertSuccessful();
    expect(ProductionCheckCommand::KNOWN_DEFAULT_PASSWORDS)->toContain('password1', 'password', '12345678', 'secret', 'admin')
        ->and(defined(ProductionCheckCommand::class.'::DEMO_PASSWORDS'))->toBeFalse();
});
