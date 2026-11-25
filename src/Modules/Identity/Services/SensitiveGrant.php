<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\MailSwitch;

/**
 * What a newly granted sensitive role (ceo, deputy_ceo, hr, system_admin) does to the account's credentials, so powers
 * never ride on something someone else may already hold (an account HR set the password of, an address HR controls):
 * - G-22: every token / refresh token / session is revoked AND the password is rotated to an unknown random one (nobody
 *   can sign in with it); the holder gets a reset link at their own address (if any, and not blocked after a recent change;
 *   with email off no link: the operator resets it with identity:reset-password);
 * - G-41 / H-29 (re-verification): any pending email change and EVERY pending two-person request (reset or first
 *   email) is cancelled, since a sensitive account's email changes on the server only and never takes the approval path.
 * Runs inside the grant's transaction.
 */
final readonly class SensitiveGrant
{
    public function __construct(private AuthTokens $tokens, private AuditLogger $audit) {}

    public function secure(User $user): void
    {
        $user->forceFill([
            'password' => Str::random(64), // hashed by the cast; known to nobody
            'must_change_password' => false, // V36 (the password is random and unknown: the holder uses the reset link)
            'pending_email' => null,
            'pending_email_token_hash' => null,
            'pending_email_expires_at' => null,
        ])->save();

        $this->tokens->revokeAll($user);

        // H-29 (re-verification): EVERY pending two-person request (reset or first email) dies with the grant: an
        // approver would otherwise read a one-time password of what is now a sensitive account.
        PasswordResetRequest::query()->where('user_id', $user->id)
            ->where('status', PasswordResetRequestStatus::Pending)
            ->update(['status' => PasswordResetRequestStatus::Cancelled, 'updated_at' => now()]);

        $this->audit->record(AuditAction::TemporaryPasswordIssued, $user, meta: ['reason' => 'sensitive_role_granted']);

        // Email off (MAIL_ENABLED=false): no link; the holder gets a new password through identity:reset-password.
        if (MailSwitch::enabled() && $user->email !== null && $user->email !== '' && $user->is_active && ! EmailChange::resetBlocked($user)) {
            Password::broker()->sendResetLink(['email' => $user->email, 'is_active' => true]);
        }
    }
}
