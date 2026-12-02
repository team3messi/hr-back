<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\EmailChange;

/**
 * V49 (owner): every signed-in user changes their OWN login email from their profile, sensitive accounts included,
 * after confirming the current password (checked by the request). The change itself is EmailChange's (G-41):
 * - email service on: nothing changes until the link sent to the NEW address is used; the old address is told;
 * - no email service: applied at once; every session ends and this device gets a new one, like a password change.
 * Either way the user's pending two-person requests are cancelled (they were about the old address).
 */
final readonly class ChangeMyEmail
{
    public function __construct(
        private EmailChange $emailChange,
        private AuthTokens $tokens,
    ) {}

    /** @return array{user: User, token: string, expires_in: int, refresh_token: string}|null null = waiting for the confirmation link */
    public function handle(User $user, string $email, ?string $ip, ?string $userAgent): ?array
    {
        return DB::transaction(function () use ($user, $email, $ip, $userAgent): ?array {
            $this->emailChange->request($user, $email, 'self');

            PasswordResetRequest::query()->where('user_id', $user->id)
                ->where('status', PasswordResetRequestStatus::Pending)
                ->update(['status' => PasswordResetRequestStatus::Cancelled, 'updated_at' => now()]);

            $fresh = User::query()->findOrFail($user->id);

            if (strcasecmp((string) $fresh->email, $email) !== 0) {
                return null;
            }

            return ['user' => $fresh] + $this->tokens->issue($fresh, null, $ip, $userAgent);
        });
    }
}
