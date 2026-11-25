<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmailChange;
use Modules\Shared\Services\MailSwitch;

/**
 * Emails a password-reset link to an ACTIVE account with this email. The outcome is never
 * revealed to the caller (no account enumeration), so nothing is returned.
 * G-41 (3): no link while the account's email changed in the last 72 h (silently, like an unknown address).
 */
final class SendPasswordResetLink
{
    /** @throws ValidationException when email is switched off (MAIL_ENABLED=false): the same answer for every address */
    public function handle(string $email): void
    {
        // No email service: refuse BEFORE looking the address up, so the answer never tells whether it exists.
        if (! MailSwitch::enabled()) {
            throw ValidationException::withMessages(['email' => __('identity.reset_by_email_unavailable')]);
        }

        $user = User::query()->where('email', $email)->first();

        if ($user instanceof User && EmailChange::resetBlocked($user)) {
            return;
        }

        Password::broker()->sendResetLink(['email' => $email, 'is_active' => true]);
    }
}
