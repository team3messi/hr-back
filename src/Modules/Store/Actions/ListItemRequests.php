<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;

/**
 * Item requests the viewer may see (store.view_all: all; others: their own, those they submitted, their
 * department subtree's). `ready` = the ready-to-hand-over list: approved or partially handed over with something
 * left, oldest first (store.handover).
 */
final class ListItemRequests
{
    /** @return LengthAwarePaginator<int, ItemRequest> */
    public function handle(User $viewer, ?ItemRequestStatus $status, ?string $employeeId, bool $ready, int $perPage): LengthAwarePaginator
    {
        $query = ItemRequest::query()->with(['employee', 'forDepartment', 'lines.item', 'approvalInstance.steps']);

        if (! $viewer->can(Permission::StoreViewAll->value)) {
            $managed = $viewer->employee?->managedDepartmentSubtreeIds() ?? [];
            // An account without an employee record (the system admin) sees only what it submitted: never compare a
            // uuid column with '' (PostgreSQL rejects it: 500).
            $query->where(fn (Builder $q) => $q
                ->when($viewer->employee_id !== null, fn (Builder $own) => $own->orWhere('employee_id', $viewer->employee_id))
                ->orWhere('submitted_by_user_id', $viewer->id)
                ->orWhereHas('employee', fn (Builder $e) => $e->whereIn('department_id', $managed)));
        }

        if ($ready) {
            $query->whereIn('status', [ItemRequestStatus::Approved, ItemRequestStatus::PartiallyHandedOver])
                ->whereHas('lines', fn (Builder $l) => $l->whereRaw('quantity_handed_over < coalesce(quantity_approved, quantity_requested)'))
                ->orderBy('created_at');
        } else {
            $query->latest();
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($employeeId !== null) {
            $query->where('employee_id', $employeeId);
        }

        return $query->paginate($perPage);
    }
}
