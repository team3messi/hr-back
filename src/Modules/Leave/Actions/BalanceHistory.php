<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\Employees\Models\Employee;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;

/**
 * Balance history of one type and year: the ledger entries (opening, accruals, grant, carry-over,
 * forfeit, adjustments, refunds) merged with one "consumed" line per request that still has active days
 * that year. Newest first, paginated.
 */
final class BalanceHistory
{
    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function handle(Employee $employee, LeaveType $type, int $year, int $perPage, int $page): LengthAwarePaginator
    {
        $ledger = LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->get()
            ->map(fn (LeaveBalanceEntry $entry): array => [
                'type' => 'ledger',
                'id' => $entry->id,
                'kind' => $entry->kind->value,
                'date' => $entry->effective_on->toDateString(),
                'month' => $entry->month,
                'amount' => $entry->amount,
                'reason' => $entry->reason,
                'leave_request_id' => $entry->leave_request_id,
                'created_by_user_id' => $entry->created_by_user_id,
                'created_at' => $entry->created_at?->toIso8601String(),
            ]);

        $consumed = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->whereHas('days', fn ($query) => $query->where('year', $year)->where('is_active', true))
            ->withSum(['days as active_amount' => fn ($query) => $query->where('year', $year)->where('is_active', true)], 'amount')
            ->get()
            ->map(fn (LeaveRequest $request): array => [
                'type' => 'consumed',
                'id' => $request->id,
                'kind' => 'leave',
                'date' => $request->starts_on->toDateString(),
                'ends_on' => $request->ends_on->toDateString(),
                'status' => $request->status->value,
                'amount' => -round((float) $request->getAttribute('active_amount'), 2),
                'created_at' => $request->created_at?->toIso8601String(),
            ]);

        /** @var Collection<int, array<string, mixed>> $items */
        $items = $ledger->concat($consumed)
            ->sortBy([['date', 'desc'], ['created_at', 'desc']])
            ->values();

        return new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );
    }
}
