<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner item, FULL tier, security review, 2026-11-23; extends H-22+ / checklist §7 #1). Target: tests/Security/Platform/.
 * `php artisan hr:production-check` must FAIL, naming the check, when:
 * (1) an ACTIVE user has a known demo email (any address @demo.test, case-insensitive: the demo seeders' accounts);
 * (2) an ACTIVE user's password equals a known demo / default password. The list is held in ONE constant that this test
 * reads (contract notes on the name: Modules\Shared\Console\ProductionCheckCommand::DEMO_PASSWORDS, public), and it must
 * contain at least the owner's list below, so an addition is one line;
 * disabled users are ignored; the output names the check and the count / emails only, NEVER a password or a hash;
 * (3) every demo seeder (any database/seeders/Demo*Seeder.php; DemoOrganizationSeeder must be one) refuses to run when APP_ENV=production:
 * it throws and writes nothing.
 * (4) (owner, 2026-11-23) a Demo*Seeder class in database/seeders that does NOT refuse production fails the check (named);
 * the guarded DemoOrganizationSeeder passes; the check never EXECUTES a seeder to find out (Contract note: it scans
 * database_path('seeders'), so the test points the database path at a temporary copy).
 * Tagged: fails today (none of the three exists).
 */

use Database\Seeders\DemoProbeUnguardedSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\Shared\Console\ProductionCheckCommand;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

const DEMO_MIN_PASSWORDS = ['password1', 'password', '12345678', '123456789', '123456', 'qwerty123', 'admin123', 'password123'];

/** A clean production configuration; every existing user gets a strong password (the factory default is a demo one). */
function demoBaseline(): void
{
    config([
        'app.debug' => false,
        'mail.default' => 'smtp',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)),
        'filesystems.disks.local.serve' => false,
    ]);
    app()['env'] = 'production';
    config(['app.env' => 'production']); // BE-02 setup re-alignment (2026-11-24): the check also reads config('app.env')
    DB::table('users')->update(['password' => Hash::make('Str0ng-'.bin2hex(random_bytes(8)))]);
}

/** @return array{0: int, 1: string} exit code and output of the production check */
function demoCheck(): array
{
    $code = Artisan::call('hr:production-check');

    return [$code, Artisan::output()];
}

/** @return list<string> */
function demoPasswords(): array
{
    expect(defined(ProductionCheckCommand::class.'::DEMO_PASSWORDS'))->toBeTrue('setup: ProductionCheckCommand::DEMO_PASSWORDS does not exist');

    return array_values(constant(ProductionCheckCommand::class.'::DEMO_PASSWORDS'));
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
    demoBaseline();
});

it('DEMO guard: the baseline (no demo account, strong passwords) passes', function () {
    [$code, $out] = demoCheck();
    expect($code)->toBe(0, "the baseline fails:\n{$out}");
});

it('DEMO (1): an active user with a @demo.test email (any case) fails the check, named by email; a disabled one is ignored', function () {
    foreach (['hr@demo.test', 'sysadmin@demo.test', 'Employee7@DEMO.test'] as $email) {
        $user = User::factory()->create(['email' => $email, 'password' => Hash::make('Str0ng-'.bin2hex(random_bytes(8)))]);
        [$code, $out] = demoCheck();
        expect($code)->not->toBe(0, "DEMO: an active {$email} passes the production check")
            ->and(str_contains(strtolower($out), strtolower($email)))->toBeTrue("DEMO: the failure does not name {$email}");
        $user->forceFill(['is_active' => false])->save();
        expect(demoCheck()[0])->toBe(0, "DEMO: a DISABLED {$email} still fails the check");
    }
});

it('DEMO (2): an active user whose password is any listed demo password fails the check; the output never holds the password or its hash', function () {
    $list = demoPasswords();
    expect(array_values(array_diff(DEMO_MIN_PASSWORDS, $list)))->toBe([], 'DEMO: the constant misses passwords from the owner\'s list');
    $user = $this->w->opsWorker->fresh();
    $fail = [];
    foreach ($list as $password) {
        $hash = Hash::make($password);
        $user->forceFill(['password' => $hash, 'is_active' => true])->save();
        [$code, $out] = demoCheck();
        if ($code === 0) {
            $fail[] = "an active user with \"{$password}\" passes";
        }
        if (str_contains($out, $password) || str_contains($out, $hash)) {
            $fail[] = "the output prints the password \"{$password}\" or its hash";
        }
        $user->forceFill(['is_active' => false])->save();
        if (demoCheck()[0] !== 0) {
            $fail[] = "a DISABLED user with \"{$password}\" still fails the check";
        }
    }
    expect($fail)->toBe([], "DEMO:\n".implode("\n", $fail));
});

/**
 * Runs a seeder like db:seed does (container call of run), inside a savepoint; returns [threw, rows written].
 * $prerequisites run first OUTSIDE production (e.g. the organization a scenario seeder builds on) and are not counted.
 *
 * @param  list<string>  $prerequisites
 */
function demoRunSeeder(string $seeder, array $prerequisites = []): array
{
    $tables = ['users', 'employees', 'departments', 'job_titles', 'leave_requests', 'complaints', 'approval_instances'];
    $threw = false;
    $env = app()->environment();
    DB::beginTransaction(); // outer savepoint: everything is undone afterwards
    try {
        app()['env'] = 'testing';
        foreach ($prerequisites as $prerequisite) {
            app($prerequisite)->setContainer(app())->__invoke();
        }
        app()['env'] = $env;
        $before = array_map(fn (string $t): int => DB::table($t)->count(), $tables);
        DB::beginTransaction(); // inner savepoint: a throw rolls back only this, so the counts below still work
        try {
            app($seeder)->setContainer(app())->__invoke();
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $threw = mb_substr($e->getMessage(), 0, 200);
        }
        $after = array_map(fn (string $t): int => DB::table($t)->count(), $tables);
    } finally {
        DB::rollBack();
    }

    return [$threw !== false, $after !== $before, is_string($threw) ? $threw : ''];
}

it('DEMO (3): every demo seeder refuses to run in production (throws) and writes nothing; it still runs outside production', function () {
    $seeders = collect(glob(base_path('database/seeders/Demo*Seeder.php')) ?: [])
        ->map(fn (string $f): string => 'Database\\Seeders\\'.basename($f, '.php'))->all();
    expect(in_array('Database\\Seeders\\DemoOrganizationSeeder', $seeders, true))->toBeTrue('setup: DemoOrganizationSeeder is missing');
    // The organization seeder first: other demo seeders build on it (it is their prerequisite, never counted).
    usort($seeders, fn (string $a, string $b): int => ($b === 'Database\\Seeders\\DemoOrganizationSeeder') <=> ($a === 'Database\\Seeders\\DemoOrganizationSeeder'));
    DB::table('departments')->update(['code' => DB::raw("code || '-cw'")]); // the demo seeder creates IT / ADM codes too
    $this->w->ceo->removeRole('ceo');             // one CEO seat and one Deputy seat: the demo seeder takes them
    $this->w->deputy->removeRole('deputy_ceo');
    $fail = [];
    foreach ($seeders as $seeder) {
        $prerequisites = $seeder === 'Database\\Seeders\\DemoOrganizationSeeder' ? [] : ['Database\\Seeders\\DemoOrganizationSeeder'];
        app()['env'] = 'testing'; // control: outside production the seeder works, so a production throw is the guard
        [$threw, $wrote, $why] = demoRunSeeder($seeder, $prerequisites);
        if ($threw || ! $wrote) {
            $fail[] = "setup: {$seeder} does not run outside production (threw: {$why}, wrote: ".json_encode($wrote).')';
        }
        app()['env'] = 'production';
        [$threw, $wrote] = demoRunSeeder($seeder, $prerequisites);
        if (! $threw) {
            $fail[] = "{$seeder} ran in production without throwing";
        }
        if ($wrote) {
            $fail[] = "{$seeder} wrote rows in production";
        }
    }
    expect($fail)->toBe([], "DEMO:\n".implode("\n", $fail));
});

it('DEMO (4, owner): the check fails when a Demo*Seeder in database/seeders does NOT refuse production; it never runs a seeder to find out', function () {
    if (! class_exists('Database\\Seeders\\DemoProbeUnguardedSeeder', false)) {
        eval('namespace Database\Seeders; final class DemoProbeUnguardedSeeder extends \Illuminate\Database\Seeder { public static bool $ran = false; public function run(): void { self::$ran = true; } }');
    }
    $dir = sys_get_temp_dir().'/hr-demo-seeders-'.bin2hex(random_bytes(6));
    mkdir($dir.'/seeders', 0777, true);
    copy(base_path('database/seeders/DemoOrganizationSeeder.php'), $dir.'/seeders/DemoOrganizationSeeder.php'); // the guarded one
    file_put_contents($dir.'/seeders/DemoProbeUnguardedSeeder.php', "<?php\n\nnamespace Database\\Seeders;\n\nuse Illuminate\\Database\\Seeder;\n\nfinal class DemoProbeUnguardedSeeder extends Seeder\n{\n    public static bool \$ran = false;\n\n    public function run(): void\n    {\n        self::\$ran = true;\n    }\n}\n");
    $original = database_path();
    try {
        app()->useDatabasePath($dir);
        [$code, $out] = demoCheck();
        expect($code)->not->toBe(0, 'DEMO (4): an unguarded demo seeder passes the production check')
            ->and(str_contains($out, 'DemoProbeUnguardedSeeder'))->toBeTrue('DEMO (4): the failure does not name the unguarded seeder')
            ->and(DemoProbeUnguardedSeeder::$ran)->toBeFalse('DEMO (4): the check RAN a seeder to test it (it must never execute one)');

        unlink($dir.'/seeders/DemoProbeUnguardedSeeder.php'); // only the guarded DemoOrganizationSeeder left → passes
        expect(demoCheck()[0])->toBe(0, 'DEMO (4): the guarded DemoOrganizationSeeder alone fails the check');
    } finally {
        app()->useDatabasePath($original);
        array_map('unlink', glob($dir.'/seeders/*') ?: []);
        @rmdir($dir.'/seeders');
        @rmdir($dir);
    }
});

it('DEMO (4) bypass: a seeder that uses the guard trait but overrides __invoke (defeating it) still fails the check', function () {
    $dir = sys_get_temp_dir().'/hr-demo-seeders-'.bin2hex(random_bytes(6));
    mkdir($dir.'/seeders', 0777, true);
    copy(base_path('database/seeders/DemoOrganizationSeeder.php'), $dir.'/seeders/DemoOrganizationSeeder.php');
    file_put_contents($dir.'/seeders/DemoOverrideSeeder.php', <<<'PHP'
        <?php

        namespace Database\Seeders;

        use Database\Seeders\Concerns\RefusesProduction;
        use Illuminate\Database\Seeder;

        final class DemoOverrideSeeder extends Seeder
        {
            use RefusesProduction;

            public function __invoke(array $parameters = []): mixed
            {
                return $this->run();
            }

            public function run(): void
            {
            }
        }
        PHP);
    $original = database_path();
    try {
        app()->useDatabasePath($dir);
        [$code, $out] = demoCheck();
        expect($code)->not->toBe(0, 'DEMO (4): a seeder that overrides the guard\'s __invoke passes the production check')
            ->and(str_contains($out, 'DemoOverrideSeeder'))->toBeTrue();
    } finally {
        app()->useDatabasePath($original);
        array_map('unlink', glob($dir.'/seeders/*') ?: []);
        @rmdir($dir.'/seeders');
        @rmdir($dir);
    }
});

it('DEMO (4) bypass variants: case, alias, insteadof and a guard on another class in the same file all fail the check', function () {
    $variants = [
        'DemoUpperSeeder' => "final class DemoUpperSeeder extends Seeder\n{\n    use RefusesProduction;\n\n    public function __INVOKE(array \$p = []): mixed\n    {\n        return null;\n    }\n}",
        'DemoAliasSeeder' => "final class DemoAliasSeeder extends Seeder\n{\n    use RefusesProduction {\n        __invoke as protected guarded;\n    }\n}",
        'DemoInsteadSeeder' => "trait Bypass\n{\n    public function __invoke(array \$p = []): mixed\n    {\n        return null;\n    }\n}\n\nfinal class DemoInsteadSeeder extends Seeder\n{\n    use RefusesProduction, Bypass {\n        Bypass::__invoke insteadof RefusesProduction;\n    }\n}",
        'DemoTwoClassSeeder' => "final class Helper\n{\n    use RefusesProduction;\n}\n\nfinal class DemoTwoClassSeeder extends Seeder\n{\n}",
    ];
    $original = database_path();
    $fail = [];
    foreach ($variants as $class => $body) {
        $dir = sys_get_temp_dir().'/hr-demo-seeders-'.bin2hex(random_bytes(6));
        mkdir($dir.'/seeders', 0777, true);
        file_put_contents($dir."/seeders/{$class}.php", "<?php\n\nnamespace Database\\Seeders;\n\nuse Database\\Seeders\\Concerns\\RefusesProduction;\nuse Illuminate\\Database\\Seeder;\n\n{$body}\n");
        try {
            app()->useDatabasePath($dir);
            [$code, $out] = demoCheck();
            if ($code === 0 || ! str_contains($out, $class)) {
                $fail[] = "{$class} passes the check";
            }
        } finally {
            app()->useDatabasePath($original);
            array_map('unlink', glob($dir.'/seeders/*') ?: []);
            @rmdir($dir.'/seeders');
            @rmdir($dir);
        }
    }
    expect($fail)->toBe([], "DEMO (4):\n".implode("\n", $fail));
});
