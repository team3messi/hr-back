<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;

/**
 * "Pending my action" (D4): pending steps the user can decide now: assigned to them, assigned to a manager
 * who delegated to them today, or waiting for one of their roles. Never their own requests (D3) nor
 * requests in which they approved an earlier step (E1). Oldest first.
 */
final class ListApprovalInbox
{
    /**
     * @param  array{0: 'person'|'role', 1: string|null}|null  $approverKind  narrows to person- or role-assigned steps
     * @return LengthAwarePaginator<int, ApprovalInstanceStep>
     */
    public function handle(User $user, ?RequestType $requestType, int $perPage, ?array $approverKind = null): LengthAwarePaginator
    {
        return $this->pendingSteps($user, $requestType)
            // Dashboard: count e.g. the HR-step approvals apart; applied after the inbox rule, so it only narrows.
            ->when($approverKind !== null && $approverKind[0] === 'person', fn (Builder $q) => $q->whereNotNull('assigned_employee_id'))
            ->when($approverKind !== null && $approverKind[0] === 'role', fn (Builder $q) => $q->whereNull('assigned_employee_id')->where('assigned_role', $approverKind[1] ?? null))
            ->with(['instance.requester.department', 'instance.submitter', 'assignedEmployee'])
            ->orderBy('activated_at')
            ->orderBy('id')
            ->paginate($perPage);
    }

    /**
     * The inbox rule itself (D3 / D4 / E1, delegations), unordered: also used by the requests feed (F2 awaiting_me).
     *
     * @return Builder<ApprovalInstanceStep>
     */
    public function pendingSteps(User $user, ?RequestType $requestType): Builder
    {
        $employeeId = $user->employee_id;
        $roles = $user->getRoleNames()->all();
        // V29: the CEO and the Deputy CEO never decide a step as a delegate (existing delegations to them are ignored).
        $executive = $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
        $delegatorIds = $employeeId === null || $executive ? [] : Delegation::query()
            ->activeOn(now())
            ->where('delegate_employee_id', $employeeId)
            ->pluck('delegator_employee_id')
            ->all();

        return ApprovalInstanceStep::query()
            ->where('status', StepStatus::Pending)
            ->where(function (Builder $query) use ($employeeId, $delegatorIds, $roles, $executive): void {
                // L-V29d: the CEO / Deputy never see a manager step, even one still assigned to them.
                $query->whereIn('assigned_employee_id', $executive ? [] : array_values(array_filter([$employeeId, ...$delegatorIds], is_string(...))))
                    ->orWhereIn('assigned_role', $roles);
            })
            ->whereHas('instance', function (Builder $instance) use ($employeeId, $requestType): void {
                $instance->where('status', InstanceStatus::Pending)
                    ->when($requestType, fn (Builder $q, RequestType $type) => $q->where('request_type', $type->value))
                    ->when($employeeId, fn (Builder $q, string $id) => $q->where('requester_employee_id', '!=', $id));
            })
            // E1: not when the user (or the manager they acted for) approved an earlier step of the request,
            // unless the step went to them as a last resort (no other approver).
            ->where(fn (Builder $e1) => $e1->whereExists(fn (QueryBuilder $relaxed) => $relaxed
                ->from('approval_events')
                ->whereColumn('approval_events.approval_instance_step_id', 'approval_instance_steps.id')
                ->where('approval_events.type', 'assigned')
                ->whereRaw("approval_events.meta->>'reason' = ?", ['no_other_approver']))
                ->orWhereNotExists(function (QueryBuilder $earlier) use ($user, $employeeId): void {
                    $earlier->from('approval_instance_steps as earlier')
                        ->whereColumn('earlier.approval_instance_id', 'approval_instance_steps.approval_instance_id')
                        ->whereColumn('earlier.position', '<', 'approval_instance_steps.position')
                        ->where(function (QueryBuilder $q) use ($user, $employeeId): void {
                            $q->where(fn ($approved) => $approved->where('earlier.status', StepStatus::Approved->value)
                                ->where(fn ($who) => $who->where('earlier.decided_by_user_id', $user->id)
                                    ->when($employeeId, fn ($w, string $id) => $w->orWhere('earlier.on_behalf_of_employee_id', $id))))
                                ->orWhere(fn ($skipped) => $skipped->where('earlier.status', StepStatus::Skipped->value)
                                    ->where('earlier.skip_reason', 'submitted_on_behalf')
                                    ->whereExists(fn ($sub) => $sub->from('approval_instances as own')
                                        ->whereColumn('own.id', 'earlier.approval_instance_id')
                                        ->where('own.submitted_by_user_id', $user->id)));
                        });
                }));
    }
}
