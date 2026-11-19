<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\Password;

/**
 * Emails a password-reset link to an ACTIVE account with this email. The outcome is never
 * revealed to the caller (no account enumeration), so nothing is returned.
 */
final class SendPasswordResetLink
{
    public function handle(string $email): void
    {
        Password::broker()->sendResetLink(['email' => $email, 'is_active' => true]);
    }
}
