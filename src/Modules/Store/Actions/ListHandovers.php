<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Models\Handover;

/**
 * Handovers the viewer may see (store.view_all / custody.view_all: all; others: received by them, made to them, or
 * to their department subtree / its employees). K6: an employee's consumable usage history = their handovers.
 */
final class ListHandovers
{
    /** @return LengthAwarePaginator<int, Handover> */
    public function handle(User $viewer, ?string $employeeId, ?string $departmentId, ?string $itemRequestId, ?bool $acknowledged, int $perPage): LengthAwarePaginator
    {
        $query = Handover::query()->with(['lines.item', 'lines.unit', 'recipientEmployee', 'recipientDepartment', 'receivedBy']);

        if (! $viewer->can(Permission::StoreViewAll->value) && ! $viewer->can(Permission::CustodyViewAll->value)) {
            // An account without an employee record (system admin) has no own handovers: an empty IN, never ''.
            $own = $viewer->employee_id === null ? [] : [$viewer->employee_id];
            $managed = $viewer->employee?->managedDepartmentSubtreeIds() ?? [];
            $query->where(fn (Builder $q) => $q
                ->whereIn('received_by_employee_id', $own)
                ->orWhereIn('recipient_employee_id', $own)
                ->orWhereIn('recipient_department_id', $managed)
                ->orWhereHas('recipientEmployee', fn (Builder $e) => $e->whereIn('department_id', $managed)->whereKeyNot($own)));
        }

        $query->when($employeeId !== null, fn (Builder $q) => $q->where('recipient_employee_id', $employeeId))
            ->when($departmentId !== null, fn (Builder $q) => $q->where('recipient_department_id', $departmentId))
            ->when($itemRequestId !== null, fn (Builder $q) => $q->where('item_request_id', $itemRequestId))
            ->when($acknowledged !== null, fn (Builder $q) => $acknowledged ? $q->whereNotNull('acknowledged_at') : $q->whereNull('acknowledged_at'));

        return $query->orderByDesc('handed_over_at')->paginate($perPage);
    }
}
