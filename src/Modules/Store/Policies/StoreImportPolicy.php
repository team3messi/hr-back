<?php

declare(strict_types=1);

namespace Modules\Store\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;

/**
 * Store-workbook imports (§4 "Who"): uploading needs store.import; an import is seen, chosen and confirmed by its
 * UPLOADER only, while they still hold store.import. Anyone else never learns it exists (StoreImportAccess: 404).
 */
final class StoreImportPolicy
{
    public function create(User $user): bool
    {
        return $user->can(Permission::StoreImport->value);
    }

    /** ROOMS_PLAN R10 (lead pin 7): the rooms template registers room contents, so it is HR only (inventory.manage too). */
    public function createRooms(User $user): bool
    {
        return $this->create($user) && $user->can(Permission::InventoryManage->value);
    }

    public function view(User $user, StoreImport $import): bool
    {
        return $import->uploaded_by_user_id === $user->id && $user->can(Permission::StoreImport->value);
    }

    /** Choices and the confirm: the uploader, on a ready preview that has not expired. */
    public function update(User $user, StoreImport $import): bool
    {
        return $this->view($user, $import) && $import->status === StoreImportStatus::PreviewReady && ! $import->isExpired();
    }
}
