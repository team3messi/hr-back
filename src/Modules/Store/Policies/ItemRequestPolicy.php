<?php

declare(strict_types=1);

namespace Modules\Store\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Services\HandoverAuthority;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\StepAuthority;

/**
 * - submit for an employee: oneself, or a manager for staff of their subtree (on behalf);
 * - view: ItemRequest::isVisibleTo; withdraw: the employee or the submitter;
 * - lower quantities: whoever may decide the PENDING FINAL step (HR, K5);
 * - close the rest: HR (store.adjust_stock); hand over / ready list: store.handover.
 */
final class ItemRequestPolicy
{
    public function submitFor(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id || ($user->employee?->isManagerOf($employee) ?? false);
    }

    public function view(User $user, ItemRequest $request): bool
    {
        return $request->isVisibleTo($user);
    }

    public function withdraw(User $user, ItemRequest $request): bool
    {
        return $user->employee_id === $request->employee_id || $user->id === $request->submitted_by_user_id;
    }

    public function lower(User $user, ItemRequest $request): bool
    {
        $instance = $request->approvalInstance;

        if (! $instance instanceof ApprovalInstance) {
            return false;
        }

        $last = $instance->steps()->max('position');
        $step = $instance->steps()->where('status', StepStatus::Pending)->first();

        return $step !== null && $step->position === $last && app(StepAuthority::class)->actingAs($user, $step) !== null;
    }

    public function close(User $user, ItemRequest $request): bool
    {
        return $user->can(Permission::StoreAdjustStock->value);
    }

    /** The storekeeper; HR only while no active storekeeper exists (H-11). */
    public function handOver(User $user, ItemRequest $request): bool
    {
        return HandoverAuthority::may($user);
    }
}
