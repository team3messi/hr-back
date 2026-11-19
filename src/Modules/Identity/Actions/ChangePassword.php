<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Changes the user's own password and clears the temporary-password flag. Revokes EVERY session
 * (including a stolen copy of this device's refresh cookie) and starts a new one for this device,
 * so this device stays logged in with new credentials while all others are logged out (S10).
 */
final readonly class ChangePassword
{
    public function __construct(
        private AuthTokens $tokens,
        private AuditLogger $audit,
    ) {}

    /** @return array{user: User, token: string, expires_in: int, refresh_token: string} */
    public function handle(User $user, string $newPassword, ?string $ip, ?string $userAgent): array
    {
        return DB::transaction(function () use ($user, $newPassword, $ip, $userAgent): array {
            $user->forceFill(['password' => $newPassword, 'must_change_password' => false])->save();

            $this->tokens->revokeAll($user);
            $session = $this->tokens->issue($user, null, $ip, $userAgent);

            $this->audit->record(AuditAction::PasswordChanged, $user);

            return ['user' => $user] + $session;
        });
    }
}
