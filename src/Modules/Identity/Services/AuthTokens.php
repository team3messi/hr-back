<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;

/**
 * Issues and revokes sessions: a short-lived Sanctum access token (expires after
 * `hr.auth.access_token_minutes`) linked by name to a rotating refresh-token family.
 */
final class AuthTokens
{
    public const string ACCESS_TOKEN_PREFIX = 'access:';

    /**
     * Issues a new refresh token in the family (a new family when null) and a new access token. G-35: a new family
     * starts now (the password login); a rotation carries the family's start time on.
     *
     * @return array{token: string, expires_in: int, refresh_token: string}
     */
    public function issue(User $user, ?string $familyId, ?string $ip, ?string $userAgent, ?CarbonInterface $familyStartedAt = null): array
    {
        if ($familyId === null) {
            $familyStartedAt = null;
        }

        $familyId ??= (string) Str::uuid7();
        $refreshToken = Str::random(80);

        RefreshToken::query()->create([
            'user_id' => $user->id,
            'family_id' => $familyId,
            'token_hash' => self::hash($refreshToken),
            'family_started_at' => $familyStartedAt ?? now(),
            'ip_address' => $ip,
            'user_agent' => $userAgent === null ? null : Str::limit($userAgent, 1000, ''),
        ]);

        $minutes = config()->integer('hr.auth.access_token_minutes');
        $accessToken = $user->createToken(self::ACCESS_TOKEN_PREFIX.$familyId, ['*'], now()->addMinutes($minutes));

        return ['token' => $accessToken->plainTextToken, 'expires_in' => $minutes * 60, 'refresh_token' => $refreshToken];
    }

    public static function hash(string $refreshToken): string
    {
        return hash('sha256', $refreshToken);
    }

    /** The refresh family an access token belongs to (null for tokens not issued by login/refresh). */
    public function familyOf(PersonalAccessToken $accessToken): ?string
    {
        return str_starts_with($accessToken->name, self::ACCESS_TOKEN_PREFIX)
            ? Str::after($accessToken->name, self::ACCESS_TOKEN_PREFIX)
            : null;
    }

    /**
     * Locks the user's row for the rest of the current transaction. Refresh and every revocation take
     * this lock first, so a refresh can never issue a token for a family being revoked at the same time.
     */
    public function lockUser(string $userId): ?User
    {
        return User::query()->whereKey($userId)->lockForUpdate()->first();
    }

    /** Revokes every refresh token of the family and deletes its access tokens. */
    public function revokeFamily(User $user, string $familyId): void
    {
        DB::transaction(function () use ($user, $familyId): void {
            $this->lockUser($user->id);

            $user->refreshTokens()->where('family_id', $familyId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $user->tokens()->where('name', self::ACCESS_TOKEN_PREFIX.$familyId)->delete();
        });
    }

    /** Revokes every session of the user: all refresh tokens and all access tokens. */
    public function revokeAll(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->lockUser($user->id);

            $user->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $user->tokens()->delete();

            // Nothing else may keep a browser signed in (V19): no stored web sessions. (The users table has no
            // remember_token column: this API has no "remember me" login.)
            DB::table('sessions')->where('user_id', $user->id)->delete();
        });
    }
}
