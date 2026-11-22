<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Exceptions\InvalidRefreshToken;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Exchanges a refresh token (cookie) for a new access token and ROTATES the refresh token
 * inside its family. The refresh token must exist, not be rotated or revoked, have been used
 * (or created) less than `hr.auth.refresh_inactivity_days` ago, belong to a family whose password login is less than
 * `hr.auth.refresh_absolute_days` old (G-35), and belong to an active user.
 *
 * Everything is decided under a lock on the user's row (see AuthTokens::lockUser), so concurrent
 * refreshes and revocations of the same user run one after the other.
 *
 * Re-use of a rotated token:
 * - rotated less than `hr.auth.refresh_reuse_grace_seconds` ago → a concurrent refresh (two tabs) lost
 *   the race: 401 only; the family, the cookie (the browser already holds the winner's) and the audit
 *   log are left alone;
 * - older → the token was copied: the whole family and its access tokens are revoked, the cookie is
 *   cleared and the event is audited as login_failed / refresh_token_reuse.
 */
final readonly class RefreshSession
{
    private const string CONCURRENT = 'concurrent';

    private const string REUSED = 'reused';

    private const string INVALID = 'invalid';

    public function __construct(
        private AuthTokens $tokens,
        private AuditLogger $audit,
    ) {}

    /** @return array{user: User, token: string, expires_in: int, refresh_token: string} */
    public function handle(?string $refreshToken, ?string $ip, ?string $userAgent): array
    {
        $found = $refreshToken === null ? null
            : RefreshToken::query()->where('token_hash', AuthTokens::hash($refreshToken))->first();

        if ($found === null) {
            throw new InvalidRefreshToken;
        }

        $outcome = DB::transaction(fn (): array|string => $this->rotate($found, $ip, $userAgent));

        if (is_array($outcome)) {
            return $outcome;
        }

        // CONCURRENT: keep the cookie, the browser already holds the winner's new one.
        throw new InvalidRefreshToken(forgetCookie: $outcome !== self::CONCURRENT);
    }

    /** @return array{user: User, token: string, expires_in: int, refresh_token: string}|string */
    private function rotate(RefreshToken $found, ?string $ip, ?string $userAgent): array|string
    {
        $user = $this->tokens->lockUser($found->user_id);
        $current = RefreshToken::query()->find($found->id); // re-read under the lock

        if ($user === null || $current === null) {
            return self::INVALID;
        }

        if ($current->rotated_at !== null) {
            $grace = config()->integer('hr.auth.refresh_reuse_grace_seconds', 30);

            if ($current->rotated_at->gt(now()->subSeconds($grace))) {
                return self::CONCURRENT;
            }

            $this->tokens->revokeFamily($user, $current->family_id);
            $this->audit->record(AuditAction::LoginFailed, $user, meta: [
                'reason' => 'refresh_token_reuse', 'family_id' => $current->family_id,
            ]);

            return self::REUSED;
        }

        $expiresAt = $current->lastActivity()->addDays(config()->integer('hr.auth.refresh_inactivity_days'));

        // G-35: an absolute lifetime from the password login that started the family, however often it refreshed.
        $endsAt = $current->familyStart()->addDays(config()->integer('hr.auth.refresh_absolute_days', 90));

        if ($current->revoked_at !== null || ! $user->is_active || ! $expiresAt->isFuture() || ! $endsAt->isFuture()) {
            return self::INVALID;
        }

        $current->forceFill(['rotated_at' => now(), 'last_used_at' => now()])->save();

        return ['user' => $user] + $this->tokens->issue($user, $current->family_id, $ip, $userAgent, $current->familyStart());
    }
}
