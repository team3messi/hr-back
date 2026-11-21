<?php

declare(strict_types=1);

namespace Modules\Memos\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Memos\Models\Memo;

/** Memos the user may see, newest first: all with memos.view_all; else own, submitted, and their managed subtree. */
final class ListMemos
{
    /** @return LengthAwarePaginator<int, Memo> */
    public function handle(User $user, ?MemoStatus $status, ?MemoType $type, bool $mineOnly, ?string $employeeId, int $perPage): LengthAwarePaginator
    {
        $query = Memo::query()->with(['employee', 'leaveType', 'approvalInstance.steps']);

        if ($mineOnly) {
            $query->where('employee_id', $user->employee_id);
        } elseif (! $user->can(Permission::MemosViewAll->value)) {
            $managed = $user->employee?->managedDepartmentSubtreeIds() ?? [];
            $query->where(fn (Builder $q) => $q->where('employee_id', $user->employee_id)
                ->orWhere('submitted_by_user_id', $user->id)
                ->orWhereIn('employee_id', Employee::query()->withTrashed()->select('id')->whereIn('department_id', $managed)
                    ->when($user->employee_id !== null, fn (Builder $e) => $e->whereKeyNot($user->employee_id))));
        }

        return $query
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($type !== null, fn (Builder $q) => $q->where('type', $type))
            ->when($employeeId !== null, fn (Builder $q) => $q->where('employee_id', $employeeId))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage);
    }
}
