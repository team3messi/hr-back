<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Enums\ItemRequestStatus;

final class ListItemRequestsRequest extends ListRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        // The ready-to-hand-over list is the storekeeper's.
        return $user instanceof User && (! $this->boolean('ready') || $user->can(Permission::StoreHandover->value));
    }

    protected function filterRules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(ItemRequestStatus::class)],
            'employee_id' => ['sometimes', 'uuid'],
            /** Approved / partially handed-over requests with something left, oldest first (store.handover). */
            'ready' => ['sometimes', 'boolean'],
        ];
    }

    public function statusFilter(): ?ItemRequestStatus
    {
        return $this->has('status') ? $this->enum('status', ItemRequestStatus::class) : null;
    }
}
