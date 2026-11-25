<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Workflow\Contracts\SummarizesForInbox;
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
     * @param  list<RequestType>  $types  only these request types (empty: all)
     * @param  array{0: 'person'|'role', 1: string|null}|null  $approverKind  narrows to person- or role-assigned steps
     * @return LengthAwarePaginator<int, ApprovalInstanceStep>
     */
    public function handle(User $user, array $types, int $perPage, ?array $approverKind = null): LengthAwarePaginator
    {
        $page = $this->narrow($this->pendingSteps($user, $types), $approverKind)
            ->with(['instance.requester.department', 'instance.submitter', 'instance.subject', 'instance.steps', 'assignedEmployee.user.roles'])
            ->orderBy('activated_at')
            ->orderBy('id')
            ->paginate($perPage);

        // The summary's relations, one query per request type for the whole page (never per row).
        $page->getCollection()
            ->map(fn (ApprovalInstanceStep $step): Model => $step->instance->subject)
            ->filter(fn (Model $subject): bool => $subject instanceof SummarizesForInbox)
            ->groupBy(fn (Model $subject): string => $subject::class)
            ->each(function (Collection $subjects, string $class): void {
                /** @var class-string<SummarizesForInbox> $class */
                $relations = $class::inboxRelations();

                if ($relations !== []) {
                    (new EloquentCollection($subjects->all()))->load($relations);
                }
            });

        return $page;
    }

    /**
     * The number of steps per request type in the viewer's WHOLE inbox (every page, without the type filter; the
     * approver-kind narrowing applies), every type present (0 when none): the same rule as the list, so each count
     * equals the list filtered to that type, and the dashboard counters.
     *
     * @param  array{0: 'person'|'role', 1: string|null}|null  $approverKind
     * @return array<string, int>
     */
    public function countsByType(User $user, ?array $approverKind = null): array
    {
        // The inbox rule as a subquery of step rows, then grouped by the request type (never a join inside the rule).
        $steps = $this->narrow($this->pendingSteps($user, null), $approverKind)->select('approval_instance_steps.approval_instance_id')->toBase();
        $counts = DB::query()->fromSub($steps, 'inbox')
            ->join('approval_instances', 'approval_instances.id', '=', 'inbox.approval_instance_id')
            ->groupBy('approval_instances.request_type')
            ->selectRaw('approval_instances.request_type as request_type, count(*) as aggregate')
            ->pluck('aggregate', 'request_type')
            ->all();

        $result = [];

        foreach (RequestType::cases() as $type) {
            $result[$type->value] = (int) ($counts[$type->value] ?? 0);
        }

        return $result;
    }

    /**
     * Dashboard: count e.g. the HR-step approvals apart; applied after the inbox rule, so it only narrows.
     *
     * @param  Builder<ApprovalInstanceStep>  $query
     * @param  array{0: 'person'|'role', 1: string|null}|null  $approverKind
     * @return Builder<ApprovalInstanceStep>
     */
    private function narrow(Builder $query, ?array $approverKind): Builder
    {
        return $query
            ->when($approverKind !== null && $approverKind[0] === 'person', fn (Builder $q) => $q->whereNotNull('assigned_employee_id'))
            ->when($approverKind !== null && $approverKind[0] === 'role', fn (Builder $q) => $q->whereNull('assigned_employee_id')->where('assigned_role', $approverKind[1] ?? null));
    }

    /**
     * The inbox rule itself (D3 / D4 / E1, delegations), unordered: also used by the requests feed (F2 awaiting_me).
     *
     * @param  RequestType|list<RequestType>|null  $types  only these request types (null or empty: all)
     * @return Builder<ApprovalInstanceStep>
     */
    public function pendingSteps(User $user, RequestType|array|null $types): Builder
    {
        $typeValues = array_map(fn (RequestType $type): string => $type->value, $types instanceof RequestType ? [$types] : ($types ?? []));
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
            ->whereHas('instance', function (Builder $instance) use ($employeeId, $typeValues): void {
                $instance->where('status', InstanceStatus::Pending)
                    ->when($typeValues !== [], fn (Builder $q) => $q->whereIn('request_type', $typeValues))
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
