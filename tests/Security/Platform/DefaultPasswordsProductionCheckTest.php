<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner item, extends H-22+ / the pre-launch checklist in docs/SECURITY.md §4; rewritten 2026-11-25 when the demo seeders and
 * hr:demo-reset were removed). Target: tests/Security/Platform/.
 * `php artisan hr:production-check` must FAIL, naming DEFAULT_PASSWORDS, when an ACTIVE account signs in with a known
 * default password, whatever its email domain (or without an email). The list is ONE public constant,
 * Modules\Shared\Console\ProductionCheckCommand::KNOWN_DEFAULT_PASSWORDS, and it holds at least the owner's list below
 * (an addition is one line). Disabled accounts are ignored. The output names the check and the count / emails only,
 * NEVER a password or a hash.
 * Guards: a production-like configuration with strong passwords passes; no demo seeder and no hr:demo-reset command
 * remain.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\Shared\Console\ProductionCheckCommand;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

const DEFAULT_PASSWORDS_MINIMUM = ['password1', 'password', '12345678', '123456789', '123456', 'qwerty123', 'admin123', 'password123'];

/** A production-like configuration; every existing user gets a strong password. */
function defaultPasswordsBaseline(): void
{
    config([
        'app.debug' => false,
        'app.env' => 'production',
        'mail.default' => 'smtp',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)),
        'filesystems.disks.local.serve' => false, 'hr.auth.refresh_cookie.secure' => true, 'cors.allowed_origins' => ['https://hr.example.com'], 'hr.frontend_url' => 'https://hr.example.com',
    ]);
    app()['env'] = 'production';
    DB::table('users')->update(['password' => Hash::make('Str0ng-'.bin2hex(random_bytes(8)))]);
}

/** @return array{0: int, 1: string} exit code and output of the production check */
function defaultPasswordsCheck(): array
{
    $code = Artisan::call('hr:production-check');

    return [$code, Artisan::output()];
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-25 10:00:00');
    $this->w = CoreWorld::build();
    defaultPasswordsBaseline();
});

it('DEFAULT PASSWORDS guard: the production baseline with strong passwords passes', function () {
    [$code, $out] = defaultPasswordsCheck();
    expect($code)->toBe(0, "the baseline fails:\n{$out}");
});

it('DEFAULT PASSWORDS: the list is one public constant holding at least the owner\'s passwords', function () {
    expect(defined(ProductionCheckCommand::class.'::KNOWN_DEFAULT_PASSWORDS'))->toBeTrue('the constant KNOWN_DEFAULT_PASSWORDS does not exist');
    $list = array_values(constant(ProductionCheckCommand::class.'::KNOWN_DEFAULT_PASSWORDS'));
    expect(array_values(array_diff(DEFAULT_PASSWORDS_MINIMUM, $list)))->toBe([], 'the constant misses passwords from the owner\'s list');
});

it('DEFAULT PASSWORDS: an active account with any listed password fails the check (named); the output never holds the password or its hash; a disabled one is ignored', function () {
    $user = $this->w->opsWorker->fresh();
    $fail = [];
    $reference = null;
    foreach (ProductionCheckCommand::KNOWN_DEFAULT_PASSWORDS as $password) {
        $hash = Hash::make($password);
        $user->forceFill(['password' => $hash, 'is_active' => true])->save();
        [$code, $out] = defaultPasswordsCheck();
        if ($code === 0 || ! str_contains($out, 'DEFAULT_PASSWORDS')) {
            $fail[] = "an active account with \"{$password}\" passes or is not named";
        }
        // The output must not depend on which password matched (it would if it printed it), and never holds the hash.
        $reference ??= $out;
        if (str_contains($out, $hash) || $out !== $reference) {
            $fail[] = "the output prints the password \"{$password}\" or its hash";
        }
        $user->forceFill(['is_active' => false])->save();
        if (defaultPasswordsCheck()[0] !== 0) {
            $fail[] = "a DISABLED account with \"{$password}\" still fails the check";
        }
    }
    expect($fail)->toBe([], "DEFAULT PASSWORDS:\n".implode("\n", $fail));
});

it('DEFAULT PASSWORDS: any email domain counts, and an account without an email too', function () {
    foreach (['staff@company.example', 'HR@Demo.Test', 'x@sub.demo.test.evil', null] as $email) {
        $user = User::factory()->create(['email' => $email, 'password' => Hash::make('password1'), 'is_active' => true]);
        [$code, $out] = defaultPasswordsCheck();
        expect($code)->not->toBe(0, 'DEFAULT PASSWORDS: an active account '.($email ?? '(no email)').' with a default password passes')
            ->and($out)->toContain('DEFAULT_PASSWORDS');
        if ($email !== null) {
            expect(str_contains(strtolower($out), strtolower($email)))->toBeTrue("DEFAULT PASSWORDS: the failure does not name {$email}");
        }
        $user->forceFill(['is_active' => false])->save();
    }
    expect(defaultPasswordsCheck()[0])->toBe(0, 'DEFAULT PASSWORDS: disabled accounts still fail the check');
});

it('DEFAULT PASSWORDS guard: demo seeders refuse to run in production and no hr:demo-reset command remains', function () {
    $seeders = glob(database_path('seeders/Demo*Seeder.php')) ?: [];
    app()->detectEnvironment(fn () => 'production');

    try {
        foreach ($seeders as $file) {
            $class = 'Database\\Seeders\\'.basename($file, '.php');
            expect(fn () => app($class)->run())->toThrow(RuntimeException::class);
        }
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    expect(array_key_exists('hr:demo-reset', Artisan::all()))->toBeFalse('the hr:demo-reset command is back');
});
