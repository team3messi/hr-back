<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Custody\Models\CustodyReturn;

/**
 * Custody returns, newest first. status=pending_decision: damaged returns Administration hasn't decided yet (oldest
 * first, the work queue); decided: damaged returns with a decision.
 */
final class ListCustodyReturns
{
    /** @return LengthAwarePaginator<int, CustodyReturn> */
    public function handle(?string $status, ?ReturnCondition $condition, ?string $employeeId, int $perPage): LengthAwarePaginator
    {
        $pending = $status === 'pending_decision';

        return CustodyReturn::query()
            ->with(['record.item', 'record.unit', 'record.holderEmployee', 'record.holderDepartment'])
            ->when($pending, fn (Builder $q) => $q->where('condition', ReturnCondition::Damaged)->whereNull('decision'))
            ->when($status === 'decided', fn (Builder $q) => $q->whereNotNull('decision'))
            ->when($condition !== null, fn (Builder $q) => $q->where('condition', $condition))
            ->when($employeeId !== null, fn (Builder $q) => $q->whereHas('record', fn (Builder $r) => $r->where('holder_employee_id', $employeeId)))
            ->orderBy('returned_at', $pending ? 'asc' : 'desc')
            ->orderBy('id', $pending ? 'asc' : 'desc')
            ->paginate($perPage);
    }
}
