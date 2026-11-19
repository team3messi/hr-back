<?php

declare(strict_types=1);

namespace Modules\Memos\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\IssueStatus;
use Modules\Memos\Models\Issue;

/** Issues visible to the user: all with issues.manage / memos.view_all; else own and their managed subtree. */
final class ListIssues
{
    /** @return LengthAwarePaginator<int, Issue> */
    public function handle(User $user, ?IssueStatus $status, int $perPage): LengthAwarePaginator
    {
        $query = Issue::query()->with('reporter');

        if (! $user->can(Permission::IssuesManage->value) && ! $user->can(Permission::MemosViewAll->value)) {
            $managed = $user->employee?->managedDepartmentSubtreeIds() ?? [];
            $query->where(fn (Builder $q) => $q->where('reporter_employee_id', $user->employee_id)
                ->orWhereIn('reporter_employee_id', Employee::query()->withTrashed()->select('id')->whereIn('department_id', $managed)));
        }

        return $query->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
    }
}
