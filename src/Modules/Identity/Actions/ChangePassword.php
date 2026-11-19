<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Changes the user's own password, clears the temporary-password flag and
 * logs out every OTHER device (S10); the current token stays valid.
 */
final readonly class ChangePassword
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(User $user, string $newPassword): void
    {
        $user->forceFill(['password' => $newPassword, 'must_change_password' => false])->save();

        $current = $user->currentAccessToken();
        $others = $user->tokens();

        if ($current->exists) {
            $others->whereKeyNot($current->getKey());
        }

        $others->delete();

        $this->audit->record(AuditAction::PasswordChanged, $user);
    }
}
