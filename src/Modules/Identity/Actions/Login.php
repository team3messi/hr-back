<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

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
 */
final class Login
{
    public const int MAX_FAILED_ATTEMPTS = 5;

    public const int DECAY_SECONDS = 60;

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
        $throttleKey = 'login:'.Str::lower($login).'|'.$ip;

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_FAILED_ATTEMPTS)) {
            $this->audit->record(AuditAction::LoginThrottled, meta: ['login' => $login]);

            throw ValidationException::withMessages([
                'login' => __('identity.login_throttled', ['seconds' => RateLimiter::availableIn($throttleKey)]),
            ])->status(Response::HTTP_TOO_MANY_REQUESTS);
        }

        $user = $this->findUser($login);

        // Always run exactly one hash check, even for unknown logins (see $dummyHash).
        $passwordMatches = Hash::check($password, $user->password ?? self::$dummyHash ??= Hash::make(Str::random(40)));

        if ($user === null || ! $passwordMatches) {
            $this->fail($throttleKey, $login, 'invalid_credentials', $user);
        }

        if (! $user->is_active) {
            $this->fail($throttleKey, $login, 'account_disabled', $user);
        }

        RateLimiter::clear($throttleKey);

        // E7: remember the app language (only when the client stated one, see the controller).
        $user->forceFill(['last_login_at' => now()] + ($locale === null ? [] : ['locale' => $locale]))->save();

        $session = $this->tokens->issue($user, null, $ip, $userAgent);

        $this->audit->record(AuditAction::LoginSucceeded, $user, actorUserId: $user->id);

        return ['user' => $user] + $session;
    }

    private function findUser(string $login): ?User
    {
        return User::query()
            ->whereRaw('lower(email) = ?', [Str::lower($login)])
            ->orWhereHas('employee', fn ($query) => $query->where('employee_number', $login))
            ->first();
    }

    private function fail(string $throttleKey, string $login, string $reason, ?User $user): never
    {
        RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

        $this->audit->record(AuditAction::LoginFailed, $user, meta: ['login' => $login, 'reason' => $reason]);

        throw ValidationException::withMessages(['login' => __('identity.login_failed')]);
    }
}
