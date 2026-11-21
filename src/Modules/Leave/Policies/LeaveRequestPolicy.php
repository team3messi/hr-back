<?php

declare(strict_types=1);

namespace Modules\Leave\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveRequest;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * - view: LeaveRequest::isVisibleTo (employee, submitter, manager subtree, leave.view_all, step deciders);
 * - withdraw (pending): the employee or the submitter;
 * - cancel (approved, before the start, R16): the employee or HR (leave.record_any_date);
 * - shorten (E11): HR (leave.record_any_date);
 * - attach: the employee or the submitter while pending, or HR (leave.record_any_date);
 * - calendar: leave.view_all or any department manager (their subtree).
 */
final class LeaveRequestPolicy
{
    public const string CALENDAR = 'leave.calendar';

    public function view(User $user, LeaveRequest $request): bool
    {
        return $request->isVisibleTo($user);
    }

    public function withdraw(User $user, LeaveRequest $request): bool
    {
        return $this->isOwnerOrSubmitter($user, $request);
    }

    public function cancel(User $user, LeaveRequest $request): bool
    {
        return $user->employee_id === $request->employee_id || $user->can(Permission::LeaveRecordAnyDate->value);
    }

    /** G-10 / H-04: never one's own leave (another HR member, or the CEO / Deputy when none exists). */
    public function shorten(User $user, LeaveRequest $request): bool
    {
        return OwnRecordGuard::mayActOn($user, $request->employee_id, Permission::LeaveRecordAnyDate);
    }

    public function attach(User $user, LeaveRequest $request): bool
    {
        return ($this->isOwnerOrSubmitter($user, $request) && $request->isPending())
            || $user->can(Permission::LeaveRecordAnyDate->value);
    }

    public function calendar(User $user): bool
    {
        return $user->can(Permission::LeaveViewAll->value) || ($user->employee?->managedDepartments()->exists() ?? false);
    }

    private function isOwnerOrSubmitter(User $user, LeaveRequest $request): bool
    {
        return $user->employee_id === $request->employee_id || $user->id === $request->submitted_by_user_id;
    }
}
