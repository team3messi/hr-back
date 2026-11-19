<?php

declare(strict_types=1);

namespace Modules\Workflow\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Approval chains are read and edited by Administration (approval_chains.manage, D1). */
final class ApprovalChainPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ApprovalChainsManage->value);
    }

    public function view(User $user): bool
    {
        return $user->can(Permission::ApprovalChainsManage->value);
    }

    public function update(User $user): bool
    {
        return $user->can(Permission::ApprovalChainsManage->value);
    }
}
