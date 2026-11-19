<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Replaces a user's password with a generated temporary one (shown once), forces a change at
 * next login and logs out every device. A disabled account stays disabled (Q6).
 */
final readonly class IssueTemporaryPassword
{
    public function __construct(
        private TemporaryPasswordGenerator $passwords,
        private AuthTokens $tokens,
        private AuditLogger $audit,
    ) {}

    /** @return array{user: User, temporary_password: string} */
    public function handle(User $user): array
    {
        $temporaryPassword = $this->passwords->generate();

        $user->forceFill(['password' => $temporaryPassword, 'must_change_password' => true])->save();
        $this->tokens->revokeAll($user);

        $this->audit->record(AuditAction::TemporaryPasswordIssued, $user, meta: ['reason' => 'issued_by_admin']);

        return ['user' => $user->load(['roles', 'employee']), 'temporary_password' => $temporaryPassword];
    }
}
