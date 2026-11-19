<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Modules\Identity\Exceptions\InvalidRefreshToken;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Logs out this device or every device.
 *
 * This device: with a valid Bearer token, revokes that access token and its refresh family, plus the
 * family of the refresh cookie when it belongs to the same user. Without a (valid) Bearer token, the
 * refresh cookie alone identifies the session (an expired access token must not block logging out).
 */
final readonly class Logout
{
    public function __construct(
        private AuthTokens $tokens,
        private AuditLogger $audit,
    ) {}

    /** @throws InvalidRefreshToken when there is neither a valid Bearer token nor a known refresh cookie. */
    public function handle(?User $user, ?string $refreshToken = null, bool $allDevices = false): void
    {
        if ($user === null) {
            $this->logoutByCookie($refreshToken);

            return;
        }

        if ($allDevices) {
            $this->tokens->revokeAll($user);
        } else {
            $current = $user->currentAccessToken();

            if ($current->exists) {
                $familyId = $this->tokens->familyOf($current);
                $current->delete();

                if ($familyId !== null) {
                    $this->tokens->revokeFamily($user, $familyId);
                }
            }

            $cookieFamilyId = $refreshToken === null ? null : $user->refreshTokens()
                ->where('token_hash', AuthTokens::hash($refreshToken))
                ->value('family_id');

            if (is_string($cookieFamilyId)) {
                $this->tokens->revokeFamily($user, $cookieFamilyId);
            }
        }

        $this->audit->record(AuditAction::Logout, $user, meta: ['all_devices' => $allDevices]);
    }

    private function logoutByCookie(?string $refreshToken): void
    {
        $token = $refreshToken === null ? null
            : RefreshToken::query()->with('user')->where('token_hash', AuthTokens::hash($refreshToken))->first();
        $user = $token?->user;

        if ($token === null || $user === null) {
            throw new InvalidRefreshToken;
        }

        $this->tokens->revokeFamily($user, $token->family_id);

        $this->audit->record(AuditAction::Logout, $user, meta: ['all_devices' => false], actorUserId: $user->id);
    }
}
