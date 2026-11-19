<?php

declare(strict_types=1);

namespace Modules\Documents\Policies;

use Modules\Documents\Models\DocumentType;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** The type list is readable by any logged-in user (S9); document_types.manage (hr) changes it. */
final class DocumentTypePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::DocumentTypesManage->value);
    }

    public function update(User $user, DocumentType $type): bool
    {
        return $user->can(Permission::DocumentTypesManage->value);
    }
}
