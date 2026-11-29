<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;

/**
 * What a newly granted sensitive role (ceo, deputy_ceo, hr, system_admin) does to the account:
 * - V40 (client decision, supersedes the password rotation of G-22): every token / refresh token / session is revoked,
 *   so the holder signs in again; the password is NOT changed and no reset link is sent.
 * - G-41 / H-29 (re-verification): any pending email change and EVERY pending two-person request (reset or first
 *   email) is cancelled, since a sensitive account's email changes on the server only and never takes the approval path.
 * Runs inside the grant's transaction.
 */
final readonly class SensitiveGrant
{
    public function __construct(private AuthTokens $tokens) {}

    public function secure(User $user): void
    {
        $user->forceFill([
            'pending_email' => null,
            'pending_email_token_hash' => null,
            'pending_email_expires_at' => null,
        ])->save();

        // V40: sign the holder out everywhere; the password stays as it is.
        $this->tokens->revokeAll($user);

        // H-29 (re-verification): EVERY pending two-person request (reset or first email) dies with the grant: an
        // approver would otherwise read a one-time password of what is now a sensitive account.
        PasswordResetRequest::query()->where('user_id', $user->id)
            ->where('status', PasswordResetRequestStatus::Pending)
            ->update(['status' => PasswordResetRequestStatus::Cancelled, 'updated_at' => now()]);
    }
}
