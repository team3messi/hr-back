<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** An account holding a protected role (RoleGrantGuard::PROTECTED) was activated or deactivated: owners + CEO are told. */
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
