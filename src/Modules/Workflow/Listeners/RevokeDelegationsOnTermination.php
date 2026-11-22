<?php

declare(strict_types=1);

namespace Modules\Workflow\Listeners;

use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Workflow\Actions\RevokeDelegation;
use Modules\Workflow\Models\Delegation;

/** Q-CL2 (owner): the delegations a terminated employee GAVE are revoked (by the system, audited). */
final readonly class RevokeDelegationsOnTermination
{
    public function __construct(private RevokeDelegation $revoke, private ClearanceItems $clearance) {}

    public function handle(EmployeeTerminated $event): void
    {
        $delegations = Delegation::query()
            ->where('delegator_employee_id', $event->employeeId)
            ->whereNull('revoked_at')
            ->whereDate('ends_on', '>=', now()->toDateString())
            ->get();

        foreach ($delegations as $delegation) {
            $this->clearance->recordDone($event->employeeId, ClearanceItemKind::Delegation, $this->revoke->handle($delegation, null, __('workflow.delegation_revoked_terminated')));
        }
    }
}
