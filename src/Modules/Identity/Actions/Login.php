<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs in by email OR employee number + password and starts a new session: a short-lived access
 * token plus a refresh token (new family) that the controller puts in the HttpOnly cookie.
 *
 * Failures always return the same generic message (no account enumeration).
 * P10: 5 failed attempts per minute per login + IP, then 429 until the minute passes.
 * G-14: also 30 failed attempts per minute per IP across all logins (password spraying), then 429. IPv6
 * clients are keyed by their /64 (clientKey). Only failures
 * count, so many staff behind one office IP still log in. A throttled window writes one audit row, not one per try.
 */
final class Login
{
    public const int MAX_FAILED_ATTEMPTS = 5;

    public const int DECAY_SECONDS = 60;

    public const int MAX_FAILED_ATTEMPTS_PER_IP = 30;

    /**
     * Hash checked when the login matches no account, so unknown logins take as long as wrong
     * passwords (no timing enumeration). Computed once with the current hashing cost.
     */
    private static ?string $dummyHash = null;

    public function __construct(
        private readonly AuthTokens $tokens,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{user: User, token: string, expires_in: int, refresh_token: string} */
    public function handle(string $login, string $password, string $ip, ?string $userAgent = null, ?string $locale = null): array
    {
        $client = self::clientKey($ip);
        $throttleKey = 'login:'.Str::lower($login).'|'.$client;
        $ipKey = 'login-ip:'.$client;

        foreach ([$throttleKey => self::MAX_FAILED_ATTEMPTS, $ipKey => self::MAX_FAILED_ATTEMPTS_PER_IP] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $this->throttled($key, $login);
            }
        }

        $user = $this->findUser($login);

        // Always run exactly one hash check, even for unknown logins (see $dummyHash).
        $passwordMatches = Hash::check($password, $user->password ?? self::$dummyHash ??= Hash::make(Str::random(40)));

        if ($user === null || ! $passwordMatches) {
            $this->fail([$throttleKey, $ipKey], $login, 'invalid_credentials', $user);
        }

        if (! $user->is_active) {
            $this->fail([$throttleKey, $ipKey], $login, 'account_disabled', $user);
        }

        RateLimiter::clear($throttleKey);

        // E7: remember the app language (only when the client stated one, see the controller).
        $user->forceFill(['last_login_at' => now()] + ($locale === null ? [] : ['locale' => $locale]))->save();

        $session = $this->tokens->issue($user, null, $ip, $userAgent);

        $this->audit->record(AuditAction::LoginSucceeded, $user, actorUserId: $user->id);

        return ['user' => $user] + $session;
    }

    /**
     * The throttled client: an IPv4 address as is, an IPv6 address by its /64 prefix (one client owns a whole /64,
     * so rotating addresses inside it must not give every guess a fresh key). IPv4-mapped IPv6 counts as IPv4.
     */
    public static function clientKey(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);

        if ($packed === false) {
            return $ip;
        }

        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $v4 = inet_ntop(substr($packed, 12));

            return $v4 === false ? $ip : $v4;
        }

        return bin2hex(substr($packed, 0, 8)).'::/64';
    }

    private function findUser(string $login): ?User
    {
        return User::query()
            ->whereRaw('lower(email) = ?', [Str::lower($login)])
            ->orWhereHas('employee', fn ($query) => $query->where('employee_number', $login))
            ->first();
    }

    /** @param  list<string>  $throttleKeys */
    private function fail(array $throttleKeys, string $login, string $reason, ?User $user): never
    {
        foreach ($throttleKeys as $key) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
        }

        $this->audit->record(AuditAction::LoginFailed, $user, meta: ['login' => $login, 'reason' => $reason]);

        throw ValidationException::withMessages(['login' => __('identity.login_failed')]);
    }

    /** Answers 429; audits only the first refused try of each throttled window, so refused traffic cannot grow the log. */
    private function throttled(string $key, string $login): never
    {
        $seconds = RateLimiter::availableIn($key);

        if (Cache::add('audited:'.$key, true, max($seconds, 1))) {
            $this->audit->record(AuditAction::LoginThrottled, meta: ['login' => $login]);
        }

        throw ValidationException::withMessages([
            'login' => __('identity.login_throttled', ['seconds' => $seconds]),
        ])->status(Response::HTTP_TOO_MANY_REQUESTS);
    }
}
