<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * Dashboard: the pending approval steps a viewer may oversee. Scope FIRST: `requests.view_all` sees all,
 * a department head the requests of its managed subtree's employees; never the viewer's own requests. Then the
 * filter (`overdue`) only narrows.
 */
final class ListPendingApprovals
{
    /**
     * @param  list<RequestType>  $types  only these request types (empty: all)
     * @return LengthAwarePaginator<int, ApprovalInstanceStep>
     */
    public function handle(User $viewer, bool $overdueOnly, int $perPage, array $types = []): LengthAwarePaginator
    {
        $typeValues = array_map(fn (RequestType $type): string => $type->value, $types);
        $seesAll = $viewer->can(Permission::RequestsViewAll->value);
        $managed = $viewer->employee?->managedDepartmentSubtreeIds() ?? [];
        $own = $viewer->employee_id;

        return ApprovalInstanceStep::query()
            ->with(['instance.requester.department', 'assignedEmployee'])
            ->where('status', StepStatus::Pending)
            ->whereHas('instance', fn (Builder $instance) => $instance
                ->where('status', InstanceStatus::Pending)
                ->when($typeValues !== [], fn (Builder $q) => $q->whereIn('request_type', $typeValues))
                ->when($own !== null, fn (Builder $q) => $q->where('requester_employee_id', '!=', $own))
                ->when(! $seesAll, fn (Builder $q) => $q->whereHas('requester', fn (Builder $e) => $e->whereIn('department_id', $managed))))
            ->when($overdueOnly, fn (Builder $q) => $q->whereNotNull('escalate_at')->where('escalate_at', '<', now()))
            ->orderBy('escalate_at')
            ->orderBy('id')
            ->paginate($perPage);
    }
}
