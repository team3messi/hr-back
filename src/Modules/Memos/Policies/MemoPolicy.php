<?php

declare(strict_types=1);

namespace Modules\Memos\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Models\Issue;
use Modules\Memos\Models\Memo;

/** Memos: own or a manager on behalf (D4); see Memo::isVisibleTo; withdraw by the employee or submitter. Issues: issues.manage. */
final class MemoPolicy
{
    /** Gate ability (MemosRegistrar) for the `visible` middleware on issue routes: the same check as the issue show. */
    public const string VIEW_ISSUE = 'issues.view';

    public function submitFor(User $user, Employee $employee): bool
    {
        return $user->employee_id !== null
            && ($user->employee_id === $employee->id || ($user->employee?->isManagerOf($employee) ?? false));
    }

    public function view(User $user, Memo $memo): bool
    {
        return $memo->isVisibleTo($user);
    }

    public function withdraw(User $user, Memo $memo): bool
    {
        return $user->employee_id === $memo->employee_id || $user->id === $memo->submitted_by_user_id;
    }

    public function viewIssue(User $user, Issue $issue): bool
    {
        return $issue->isVisibleTo($user);
    }

    public function manageIssues(User $user): bool
    {
        return $user->can(Permission::IssuesManage->value);
    }

    public function isPending(Memo $memo): bool
    {
        return $memo->status === MemoStatus::Pending;
    }
}
