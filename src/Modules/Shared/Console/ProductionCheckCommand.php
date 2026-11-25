<?php

declare(strict_types=1);

namespace Modules\Shared\Console;

use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Identity\Models\User;
use Modules\Shared\Services\MailSwitch;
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
     * Known default / guessable passwords: an ACTIVE account (any email domain) signing in with one fails the check.
     * Add one per line.
     *
     * @var list<string>
     */
    public const array KNOWN_DEFAULT_PASSWORDS = [
        'password1',
        'password',
        'password123',
        '12345678',
        '123456789',
        '123456',
        'qwerty123',
        'secret',
        'admin',
        'admin123',
        'changeme',
    ];

    protected $signature = 'hr:production-check';

    /** The test-only complaints key committed in phpunit.xml (public; refused in production). */
    private const string PUBLIC_TEST_COMPLAINTS_KEY = 'base64:Zf+xne50uv88uLDy87ndRHZ/+K9ZSCO7QvcLUdpzUjQ=';

    protected $description = 'Check the production configuration (environment, debug, mail, complaints key, file serving, accounts with a known default password, the refresh cookie, https origins); fails on any problem';

    public function handle(): int
    {
        $failures = array_filter([
            'APP_ENV' => $this->environmentProblem(),
            'APP_DEBUG' => config()->boolean('app.debug') ? 'debug mode is on: errors would show code, SQL and settings.' : null,
            'MAIL_MAILER' => MailSwitch::enabled() ? $this->mailProblem() : null, // no email service: nothing to deliver
            'HR_COMPLAINTS_KEY' => $this->complaintsKeyProblem(),
            'FILESYSTEM (config/filesystems.php)' => $this->filesProblem(),
            'DEFAULT_PASSWORDS' => $this->defaultPasswordsProblem(),
            'HR_REFRESH_COOKIE_SECURE' => config('hr.auth.refresh_cookie.secure') === true ? null : 'the refresh-token cookie is not Secure: the 90-day refresh token would travel over plain HTTP (set it to true).',
            'CORS_ALLOWED_ORIGINS (FRONTEND_URL)' => $this->originsProblem(),
        ]);

        if (! MailSwitch::enabled()) {
            $this->info('INFO MAIL_ENABLED: email is disabled: no email is sent (password resets go through HR in the app); MAIL_MAILER is not checked.');
        }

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

    /**
     * RC-01: the browser origins the API trusts with credentials (CORS_ALLOWED_ORIGINS, default FRONTEND_URL) and the
     * frontend address used in reset / confirm-email links must all be https:// (never `*`). Names the origins only.
     */
    private function originsProblem(): ?string
    {
        $origins = config('cors.allowed_origins');
        $bad = [];

        foreach ([...(is_array($origins) ? $origins : []), config('hr.frontend_url')] as $origin) {
            if (! is_string($origin) || ! str_starts_with(mb_strtolower(trim($origin)), 'https://')) {
                $bad[] = is_string($origin) && $origin !== '' ? $origin : '(empty)';
            }
        }

        $patterns = config('cors.allowed_origins_patterns');

        if (is_array($patterns) && $patterns !== []) {
            $bad[] = 'allowed_origins_patterns is set (list exact https:// origins instead)';
        }

        return $bad === [] ? null : 'every trusted browser origin and FRONTEND_URL must be https://; not: '.implode(', ', array_unique($bad)).'.';
    }

    /** Active accounts whose password is a known default one: the count and emails only, never the password. */
    private function defaultPasswordsProblem(): ?string
    {
        $emails = [];

        foreach (User::query()->where('is_active', true)->orderBy('email')->cursor() as $user) {
            foreach (self::KNOWN_DEFAULT_PASSWORDS as $password) {
                if ($this->passwordIs($password, $user->password)) {
                    $emails[] = $user->email;

                    break;
                }
            }
        }

        return $emails === [] ? null : count($emails).' active account(s) sign in with a known default password (listed in KNOWN_DEFAULT_PASSWORDS): '.implode(', ', $emails).' (set a new one for each).';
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
