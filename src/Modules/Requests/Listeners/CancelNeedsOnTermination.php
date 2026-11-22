<?php

declare(strict_types=1);

namespace Modules\Requests\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * E6: when an employee is terminated, their PENDING administrative needs are cancelled through the engine
 * (reason "terminated"; the requester side and the waiting approvers are notified by the workflow listeners).
 * Each need in its own transaction, re-checked under the engine's lock; completed ones are kept.
 */
final readonly class CancelNeedsOnTermination
{
    public function __construct(private ApprovalEngine $engine, private ClearanceItems $clearance) {}

    public function handle(EmployeeTerminated $event): void
    {
        $needs = AdministrativeNeed::query()
            ->where('employee_id', $event->employeeId)
            ->where('status', AdministrativeNeedStatus::Pending)
            ->get();

        foreach ($needs as $need) {
            DB::transaction(function () use ($need): void {
                $instance = $need->refresh()->approvalInstance;

                if ($need->status === AdministrativeNeedStatus::Pending && $instance instanceof ApprovalInstance) {
                    $this->engine->cancel($instance, null, __('requests.cancelled_terminated'));
                    $this->clearance->recordDone($need->employee_id, ClearanceItemKind::AdministrativeNeed, $need); // Q-CL2
                }
            });
        }
    }
}
