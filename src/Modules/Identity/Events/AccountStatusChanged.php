<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** An account was activated or deactivated (every change; protectedRoles = its RoleGrantGuard::PROTECTED roles, maybe []). The CEO + Deputy CEO are told only when protectedRoles is not empty (V9). */
final readonly class AccountStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $protectedRoles  the protected roles the account holds */
    public function __construct(
        public string $userId,
        public bool $active,
        public array $protectedRoles,
        public ?string $actorUserId,
    ) {}
}
