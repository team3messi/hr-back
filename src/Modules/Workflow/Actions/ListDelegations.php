<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Workflow\Models\Delegation;

/**
 * Delegations visible to the user: all of them with delegations.manage (HR), otherwise only those where
 * the user is the delegator or the delegate. Newest start date first.
 */
final class ListDelegations
{
    /**
     * @param  array{delegator_employee_id: string|null, delegate_employee_id: string|null, active_on: CarbonInterface|null, include_revoked: bool}  $filters
     * @return LengthAwarePaginator<int, Delegation>
     */
    public function handle(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        $seesAll = $user->can(Permission::DelegationsManage->value);
        $employeeId = $user->employee_id;

        return Delegation::query()
            ->unless($seesAll, fn (Builder $query) => $query->where(fn (Builder $own) => $own
                ->where('delegator_employee_id', $employeeId)
                ->orWhere('delegate_employee_id', $employeeId)))
            ->when($filters['delegator_employee_id'], fn (Builder $q, string $id) => $q->where('delegator_employee_id', $id))
            ->when($filters['delegate_employee_id'], fn (Builder $q, string $id) => $q->where('delegate_employee_id', $id))
            ->when($filters['active_on'], fn (Builder $q, CarbonInterface $date) => $q->activeOn($date))
            ->unless($filters['include_revoked'], fn (Builder $q) => $q->whereNull('revoked_at'))
            ->with(['delegator', 'delegate', 'createdBy', 'revokedBy'])
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
