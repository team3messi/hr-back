<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/** Revokes the current token, or every token of the user ("log out from all devices"). */
final readonly class Logout
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(User $user, bool $allDevices = false): void
    {
        if ($allDevices) {
            $user->tokens()->delete();
        } else {
            $token = $user->currentAccessToken();

            if ($token->exists) {
                $token->delete();
            }
        }

        $this->audit->record(AuditAction::Logout, $user, meta: ['all_devices' => $allDevices]);
    }
}
