<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Models\ApprovalEvent;

/**
 * The decisions a user MADE on requests (PDF §1, the manager's file: "log of their approvals and decisions"), read
 * from the append-only approval timeline: approved / rejected events by that user, including as a delegate.
 * Newest first. Complaints are not on the approval engine, so they never appear.
 *
 * What the VIEWER may see of each row is decided here, once per page: the decider and requests.view_all holders see
 * everything; a manager looking at a subordinate's log gets no note, and the requester only when that employee is
 * in the manager's own subtree (attributes `viewer_sees_note` / `viewer_sees_employee`, never saved).
 */
final class ListApprovalDecisions
{
    /** @return LengthAwarePaginator<int, ApprovalEvent> */
    public function handle(User $viewer, User $decider, ?RequestType $requestType, ?ApprovalEventType $decision, ?CarbonImmutable $from, ?CarbonImmutable $to, int $perPage): LengthAwarePaginator
    {
        $page = ApprovalEvent::query()
            ->with(['instance.requester' => fn ($q) => $q->withTrashed(), 'step'])
            ->where('actor_user_id', $decider->id)
            ->whereIn('type', $decision === null ? [ApprovalEventType::Approved, ApprovalEventType::Rejected] : [$decision])
            ->when($requestType !== null, fn (Builder $q) => $q->whereHas('instance', fn (Builder $i) => $i->where('request_type', $requestType)))
            ->when($from !== null, fn (Builder $q) => $q->where('occurred_at', '>=', $from?->startOfDay()))
            ->when($to !== null, fn (Builder $q) => $q->where('occurred_at', '<', $to?->addDay()->startOfDay()))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        // "Acting as delegate for": one query for the whole page.
        $principalIds = $page->getCollection()->pluck('on_behalf_of_employee_id')->filter()->unique()->values()->all();
        $principals = $principalIds === [] ? collect() : Employee::query()->withTrashed()->whereKey($principalIds)->get()->keyBy('id');

        $seesAll = $viewer->id === $decider->id || $viewer->can(Permission::RequestsViewAll->value);
        $subtree = $seesAll ? [] : ($viewer->employee?->managedDepartmentSubtreeIds() ?? []);

        foreach ($page->getCollection() as $event) {
            $event->setRelation('onBehalfOf', $event->on_behalf_of_employee_id === null ? null : $principals->get($event->on_behalf_of_employee_id));
            $requester = $event->instance->requester;
            $event->setAttribute('viewer_sees_note', $seesAll);
            $event->setAttribute('viewer_sees_employee', $seesAll || $requester->id === $viewer->employee_id || in_array($requester->department_id, $subtree, true));
        }

        return $page;
    }
}
