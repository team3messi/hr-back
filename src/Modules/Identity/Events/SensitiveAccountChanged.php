<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * V21 / V9: the login e-mail of a sensitive account changed (`email_changed`) or its password was reset by e-mail link
 * (`password_reset`). Ids and role names only.
 */
final readonly class SensitiveAccountChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const string EMAIL_CHANGED = 'email_changed';

    public const string PASSWORD_RESET = 'password_reset';

    /** @param list<string> $roles */
    public function __construct(public string $userId, public string $change, public array $roles, public ?string $actorUserId) {}
}
