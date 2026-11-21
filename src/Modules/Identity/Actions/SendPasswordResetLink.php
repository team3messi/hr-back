<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\Password;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmailChange;

/**
 * Emails a password-reset link to an ACTIVE account with this email. The outcome is never
 * revealed to the caller (no account enumeration), so nothing is returned.
 * G-41 (3): no link while the account's email changed in the last 72 h (silently, like an unknown address).
 */
final class SendPasswordResetLink
{
    public function handle(string $email): void
    {
        $user = User::query()->where('email', $email)->first();

        if ($user instanceof User && EmailChange::resetBlocked($user)) {
            return;
        }

        Password::broker()->sendResetLink(['email' => $email, 'is_active' => true]);
    }
}
