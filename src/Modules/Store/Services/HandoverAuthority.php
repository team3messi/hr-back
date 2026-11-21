<?php

declare(strict_types=1);

namespace Modules\Store\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Who may hand items over (owner decision H-11 / H-24): the storekeeper (store.handover); HR ONLY while there is no
 * active storekeeper at all (an HR handover is audited; never to oneself, see HandoverService).
 */
final class HandoverAuthority
{
    public static function may(User $user): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->can(Permission::StoreHandover->value)) {
            return true;
        }

        return $user->hasRole(Role::Hr->value) && ! self::hasActiveStorekeeper();
    }

    /** An HR stand-in handover (not a store.handover holder): recorded in the audit log. */
    public static function isStandIn(User $user): bool
    {
        return ! $user->can(Permission::StoreHandover->value);
    }

    public static function hasActiveStorekeeper(): bool
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $q) => $q->where('name', Role::Storekeeper->value))
            ->exists();
    }
}
