<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Events\SensitiveAccountChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Sets a new password from an emailed reset token. Clears the temporary-password flag
 * and logs out every device.
 */
final readonly class ResetPassword
{
    public function __construct(
        private AuthTokens $tokens,
        private AuditLogger $audit,
    ) {}

    public function handle(string $email, string $token, string $newPassword): void
    {
        $status = Password::broker()->reset(
            ['email' => $email, 'token' => $token, 'password' => $newPassword, 'is_active' => true],
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password, 'must_change_password' => false])->save();
                $this->tokens->revokeAll($user);

                $this->audit->record(AuditAction::PasswordReset, $user, actorUserId: $user->id);

                $protected = RoleGrantGuard::protectedChanges([], array_values(array_filter($user->getRoleNames()->all(), is_string(...))))['added'];

                if ($protected !== []) {
                    SensitiveAccountChanged::dispatch($user->id, SensitiveAccountChanged::PASSWORD_RESET, $protected, $user->id);
                }
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __('identity.reset_token_invalid')]);
        }
    }
}
