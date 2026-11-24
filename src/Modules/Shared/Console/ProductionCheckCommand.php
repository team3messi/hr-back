<?php

declare(strict_types=1);

namespace Modules\Shared\Console;

use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Identity\Models\User;
use RuntimeException;

/**
 * Security audit H-22 / P-B07 / G-20: checks a production configuration before traffic is switched to it. Exits
 * non-zero and names every failed check by the environment variable to fix. It never prints a secret.
 */
final class ProductionCheckCommand extends Command
{
    /** Mail transports that never deliver (P-B07: reset links would land in the logs). */
    private const array UNDELIVERED_TRANSPORTS = ['log', 'array'];

    /** Transports that hand a message to a list of other mailers. */
    private const array CHAIN_TRANSPORTS = ['failover', 'roundrobin'];

    /**
     * Known demo / default passwords: an active account using one fails the check. Add one per line.
     *
     * @var list<string>
     */
    public const array DEMO_PASSWORDS = [
        'password1', // the demo accounts (DemoOrganizationSeeder)
        'password',  // the user factory default
        '12345678',
        '123456789',
        '123456',
        'qwerty123',
        'admin123',
        'password123',
    ];

    /** The domain of the demo accounts (DemoOrganizationSeeder). */
    private const string DEMO_EMAIL_DOMAIN = '@demo.test';

    /**
     * The marker a database/seeders/Demo*Seeder class must use (in its class body) to show it refuses production. Read
     * from the source, never by running or loading the seeder.
     */
    public const string PRODUCTION_GUARD_TRAIT = 'Database\\Seeders\\Concerns\\RefusesProduction';

    protected $signature = 'hr:production-check';

    /** The test-only complaints key committed in phpunit.xml (public; refused in production). */
    private const string PUBLIC_TEST_COMPLAINTS_KEY = 'base64:Zf+xne50uv88uLDy87ndRHZ/+K9ZSCO7QvcLUdpzUjQ=';

    protected $description = 'Check the production configuration (environment, debug, mail, complaints key, file serving, demo accounts / passwords / seeders); fails on any problem';

    public function handle(): int
    {
        $failures = array_filter([
            'APP_ENV' => $this->environmentProblem(),
            'APP_DEBUG' => config()->boolean('app.debug') ? 'debug mode is on: errors would show code, SQL and settings.' : null,
            'MAIL_MAILER' => $this->mailProblem(),
            'HR_COMPLAINTS_KEY' => $this->complaintsKeyProblem(),
            'FILESYSTEM (config/filesystems.php)' => $this->filesProblem(),
            'DEMO_ACCOUNTS' => $this->demoAccountsProblem(),
            'DEMO_PASSWORDS' => $this->demoPasswordsProblem(),
            'DEMO_SEEDERS (database/seeders)' => $this->demoSeedersProblem(),
        ]);

        foreach ($failures as $name => $problem) {
            $this->error("FAIL {$name}: {$problem}");
        }

        if ($failures !== []) {
            $this->line(count($failures).' check(s) failed.');

            return self::FAILURE;
        }

        $this->info('All production checks passed.');

        return self::SUCCESS;
    }

    /**
     * APP_ENV must be exactly `production`: Laravel's environment check is case- and space-sensitive, so `Production`
     * or ` production` would silently switch off every production-only guard (BE-02).
     */
    private function environmentProblem(): ?string
    {
        $env = config('app.env');
        $container = $this->laravel->environment();

        return $env === 'production' && $container === 'production'
            ? null
            : 'must be exactly "production" (lowercase, no spaces); production-only safeguards are off otherwise.';
    }

    /** The default mailer, followed through failover / round-robin chains, must only use delivering transports. */
    private function mailProblem(): ?string
    {
        $default = config('mail.default');
        $bad = $this->undeliveredMailers(is_string($default) ? $default : '', []);

        return $bad === [] ? null : 'mail is not delivered by '.implode(', ', $bad).' (log/array): password-reset links would land in the logs.';
    }

    /**
     * @param  list<string>  $seen
     * @return list<string> the mailers in the chain that do not deliver (or do not exist)
     */
    private function undeliveredMailers(string $name, array $seen): array
    {
        if (in_array($name, $seen, true)) {
            return [];
        }

        $mailer = config("mail.mailers.{$name}");

        if (! is_array($mailer)) {
            return ["{$name} (not configured)"];
        }

        $transport = $mailer['transport'] ?? null;

        if (in_array($transport, self::UNDELIVERED_TRANSPORTS, true)) {
            return [$name];
        }

        if (! in_array($transport, self::CHAIN_TRANSPORTS, true)) {
            return [];
        }

        $bad = [];

        foreach (is_array($mailer['mailers'] ?? null) ? $mailer['mailers'] : [] as $next) {
            $bad = [...$bad, ...(is_string($next) ? $this->undeliveredMailers($next, [...$seen, $name]) : [])];
        }

        return $bad;
    }

    /** Why the dedicated complaints key (HR_COMPLAINTS_KEY, or the file in HR_COMPLAINTS_KEY_FILE) is not usable, or null. */
    private function complaintsKeyProblem(): ?string
    {
        $key = config('hr.complaints.key');
        $file = config('hr.complaints.key_file');

        if (! is_string($key) || $key === '') {
            if (! is_string($file) || $file === '') {
                return 'no dedicated complaints key (set HR_COMPLAINTS_KEY or HR_COMPLAINTS_KEY_FILE).';
            }

            $real = realpath($file);

            if ($real === false || ! is_file($real) || ! is_readable($real)) {
                return 'HR_COMPLAINTS_KEY_FILE does not point to a readable file.';
            }

            if ($this->isWithin($real, base_path())) {
                return 'HR_COMPLAINTS_KEY_FILE must be outside the application directory.';
            }

            $contents = file_get_contents($real);
            $key = $contents === false ? '' : trim($contents);
        }

        $raw = self::rawKey($key);
        $cipher = config()->string('app.cipher');

        if ($raw === null || ! Encrypter::supported($raw, $cipher)) {
            return "the complaints key must be \"base64:\" + a random key for {$cipher} (like APP_KEY).";
        }

        // The test-only key committed in phpunit.xml is public (it is in the repository history): never in production.
        if (hash_equals(self::rawKey(self::PUBLIC_TEST_COMPLAINTS_KEY) ?? '', $raw)) {
            return 'the complaints key is the public test key from phpunit.xml: generate a new random key.';
        }

        // Compare the decoded bytes, so another spelling of the same key (no '=' padding) is caught; previous
        // APP_KEYs (key rotation) count too.
        $previous = config('app.previous_keys');
        $appKeys = [config('app.key'), ...(is_array($previous) ? $previous : [])];

        foreach ($appKeys as $appKey) {
            if (is_string($appKey) && hash_equals(self::rawKey($appKey) ?? $appKey, $raw)) {
                return 'the complaints key must differ from APP_KEY (and its previous keys).';
            }
        }

        return null;
    }

    /** Active accounts with a demo email (any @demo.test address, any case), named by email. */
    private function demoAccountsProblem(): ?string
    {
        $emails = User::query()
            ->where('is_active', true)
            ->whereRaw('lower(email) like ?', ['%'.self::DEMO_EMAIL_DOMAIN])
            ->orderBy('email')
            ->pluck('email')
            ->all();

        return $emails === [] ? null : count($emails).' active demo account(s): '.implode(', ', $emails).' (disable or delete them).';
    }

    /** Active accounts whose password is a known demo / default one: the count and emails only, never the password. */
    private function demoPasswordsProblem(): ?string
    {
        $emails = [];

        foreach (User::query()->where('is_active', true)->orderBy('email')->cursor() as $user) {
            foreach (self::DEMO_PASSWORDS as $password) {
                if ($this->passwordIs($password, $user->password)) {
                    $emails[] = $user->email;

                    break;
                }
            }
        }

        return $emails === [] ? null : count($emails).' active account(s) sign in with a known demo secret (listed in DEMO_PASSWORDS): '.implode(', ', $emails).' (set a new one for each).';
    }

    private function passwordIs(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            return false;
        }

        try {
            return Hash::check($password, $hash);
        } catch (RuntimeException) {
            return false; // a hash of another algorithm cannot be one of ours
        }
    }

    /**
     * Every database/seeders/Demo*Seeder.php must use the production guard trait in its class body. Decided from the
     * source tokens only: no seeder is loaded or run.
     */
    private function demoSeedersProblem(): ?string
    {
        $unguarded = [];

        foreach (glob(database_path('seeders').DIRECTORY_SEPARATOR.'Demo*Seeder.php') ?: [] as $file) {
            $source = file_get_contents($file);

            if ($source === false || ! self::usesGuardTrait($source, 'Database\\Seeders\\'.basename($file, '.php'))) {
                $unguarded[] = basename($file, '.php');
            }
        }

        return $unguarded === [] ? null : implode(', ', $unguarded).' do(es) not refuse production (use '.self::PRODUCTION_GUARD_TRAIT.').';
    }

    /**
     * True when the seeder class $seeder (the class named after the file: the one db:seed loads) is declared in $source,
     * uses the guard trait itself (imported short name, alias or fully qualified), and nothing in its body can defeat it
     * (L-DEMO1): no own __invoke, no adaptation block (`use … { … }`) on the guard trait, no other adaptation naming
     * __invoke. Other classes or traits in the file do not count.
     */
    private static function usesGuardTrait(string $source, string $seeder): bool
    {
        $namespace = '';
        $imports = [];
        $depth = 0;
        $bodies = []; // open class-like bodies: [depth, fully qualified name]
        $pending = null;
        $found = false;
        $guarded = false;
        $previous = null;
        $tokens = token_get_all($source);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;

            if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $before = $previous;
            $previous = $id ?? $text;
            $top = $bodies === [] ? null : $bodies[array_key_last($bodies)];
            $inSeeder = $top !== null && $top[0] === $depth && strcasecmp($top[1], $seeder) === 0;

            if ($id === T_NAMESPACE && $depth === 0) {
                [$namespace, $i] = self::readName($tokens, $i + 1);
                $i--;
            } elseif ($id === T_USE && $depth === 0) {
                [$name, $i] = self::readName($tokens, $i + 1);
                [$alias, $i] = self::readAlias($tokens, $i, $name);
                $imports[strtolower($alias)] = ltrim($name, '\\');
                $i--;
            } elseif (in_array($id, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true) && $before !== T_DOUBLE_COLON) { // not Foo::class
                [$name] = self::readName($tokens, $i + 1);
                $pending = $name === '' ? '' : ltrim($namespace.'\\'.$name, '\\'); // '' = anonymous class
            } elseif ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                if ($pending !== null) {
                    $bodies[] = [$depth, $pending];
                    $found = $found || strcasecmp($pending, $seeder) === 0;
                    $pending = null;
                }
            } elseif ($text === '}') {
                if ($top !== null && $top[0] === $depth) {
                    array_pop($bodies);
                }
                $depth--;
            } elseif ($id === T_FUNCTION && $inSeeder) {
                [$method, $i] = self::readName($tokens, self::skip($tokens, $i + 1, ['&']));
                if (strcasecmp($method, '__invoke') === 0) {
                    return false; // the seeder's own __invoke replaces the guard's
                }
                $i--;
            } elseif ($id === T_USE && $inSeeder) {
                $usesGuard = false;
                do {
                    [$name, $i] = self::readName($tokens, $i + 1);
                    $usesGuard = $usesGuard || strcasecmp(self::resolve($name, $namespace, $imports), self::PRODUCTION_GUARD_TRAIT) === 0;
                    $i = self::skip($tokens, $i, []);
                    $next = $tokens[$i] ?? null;
                } while ($next === ',');

                if ($next === '{') {
                    [$touchesInvoke, $i] = self::readAdaptations($tokens, $i);
                    if ($usesGuard || $touchesInvoke) {
                        return false;
                    }
                }
                $guarded = $guarded || $usesGuard;
            }
        }

        return $found && $guarded;
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @param  list<string>  $also  extra tokens to skip, by text (`&` is an array token since PHP 8.1)
     * @return int the index of the first token from $i that is not whitespace, a comment or one of $also
     */
    private static function skip(array $tokens, int $i, array $also): int
    {
        $count = count($tokens);

        while ($i < $count) {
            $token = $tokens[$i];
            $skippable = is_array($token)
                ? in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true) || in_array($token[1], $also, true)
                : in_array($token, $also, true);

            if (! $skippable) {
                break;
            }

            $i++;
        }

        return $i;
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: bool, 1: int} whether the trait-use adaptation block opening at $i names __invoke, and the index of its closing brace
     */
    private static function readAdaptations(array $tokens, int $i): array
    {
        $touchesInvoke = false;
        $count = count($tokens);

        for ($i++; $i < $count && $tokens[$i] !== '}'; $i++) {
            $token = $tokens[$i];

            if (is_array($token) && str_contains(strtolower($token[1]), '__invoke')) {
                $touchesInvoke = true;
            }
        }

        return [$touchesInvoke, $i];
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: string, 1: int} the name read from $i (whitespace skipped) and the index of the token after it
     */
    private static function readName(array $tokens, int $i): array
    {
        $name = '';
        $count = count($tokens);

        while ($i < $count) {
            $token = $tokens[$i];

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $i++;

                continue;
            }

            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                $name .= $token[1];
                $i++;

                continue;
            }

            break;
        }

        return [$name, $i];
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: string, 1: int} the import's alias (its last segment when none) and the index after it
     */
    private static function readAlias(array $tokens, int $i, string $name): array
    {
        $j = $i;

        while (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }

        if (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_AS) {
            return self::readName($tokens, $j + 1);
        }

        return [Str::afterLast($name, '\\'), $i];
    }

    /** @param  array<string, string>  $imports */
    private static function resolve(string $name, string $namespace, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $first = Str::before($name, '\\');
        $import = $imports[strtolower($first)] ?? null;

        if ($import !== null) {
            return $first === $name ? $import : $import.'\\'.Str::after($name, '\\');
        }

        return ltrim($namespace.'\\'.$name, '\\');
    }

    /** The raw bytes of a "base64:…" key (null when it is not one). */
    private static function rawKey(string $key): ?string
    {
        if (! Str::startsWith($key, 'base64:')) {
            return null;
        }

        $raw = base64_decode(Str::after($key, 'base64:'), true);

        return $raw === false ? null : $raw;
    }

    /**
     * G-20: no disk is served over HTTP, and no public link or public-URL disk reaches the private files
     * (storage/app/private: complaint files, documents, attachments).
     */
    private function filesProblem(): ?string
    {
        $private = storage_path('app/private');
        $problems = [];
        $disks = config('filesystems.disks');

        foreach (is_array($disks) ? $disks : [] as $name => $disk) {
            if (! is_array($disk)) {
                continue;
            }

            if (($disk['serve'] ?? false) === true) {
                $problems[] = "disk {$name} is served over HTTP (serve must be false)";
            }

            $root = $disk['root'] ?? null;

            if ($name !== 'local' && is_string($root) && $this->isWithin($root, $private) && (($disk['url'] ?? null) !== null || ($disk['visibility'] ?? null) === 'public')) {
                $problems[] = "disk {$name} publishes the private files";
            }
        }

        $links = config('filesystems.links');

        foreach (is_array($links) ? $links : [] as $link => $target) {
            if (is_string($target) && ($this->isWithin($target, $private) || $this->isWithin($private, $target))) {
                $problems[] = "the public link {$link} reaches the private files";
            }
        }

        return $problems === [] ? null : implode('; ', $problems).'.';
    }

    /** True when $path is $dir or inside it (symlinks resolved when the paths exist). */
    private function isWithin(string $path, string $dir): bool
    {
        $path = rtrim(realpath($path) ?: $path, DIRECTORY_SEPARATOR);
        $dir = rtrim(realpath($dir) ?: $dir, DIRECTORY_SEPARATOR);

        return $path === $dir || str_starts_with($path, $dir.DIRECTORY_SEPARATOR);
    }
}
