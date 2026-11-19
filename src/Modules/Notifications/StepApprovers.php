<?php

declare(strict_types=1);

namespace Modules\Notifications;

use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\ApproverResolver;

/**
 * The users who may decide an approval step now (the people to notify about it): the assigned manager and
 * their usable delegate today, or the active users of the assigned role except the requester and earlier
 * approvers (D3, E1). Mirrors the engine's rules through ApproverResolver.
 */
final readonly class StepApprovers
{
    public function __construct(private ApproverResolver $resolver) {}

    /** @return list<User> */
    public function of(ApprovalInstanceStep $step): array
    {
        $instance = $step->instance;
        $assignee = $step->assignedEmployee;

        if ($assignee instanceof Employee) {
            $delegate = $this->resolver->delegateFor($assignee, now(), $instance->requester);

            return array_values(array_filter([$assignee->user, $delegate?->user], fn (?User $user): bool => $user instanceof User));
        }

        if ($step->assigned_role === null) {
            return [];
        }

        $exclusions = $this->resolver->exclusionsForStep($step); // a last-resort step (E15) excludes only the requester
        $excludedEmployees = [$instance->requester_employee_id, ...$exclusions->employeeIds];

        return array_values(User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $query) => $query->where('name', $step->assigned_role))
            ->whereNotIn('id', $exclusions->userIds)
            ->where(fn (Builder $query) => $query->whereNull('employee_id')->orWhereNotIn('employee_id', $excludedEmployees))
            ->get()
            ->all());
    }
}
