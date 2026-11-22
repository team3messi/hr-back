<?php

declare(strict_types=1);

namespace Modules\Memos\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Models\Memo;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * Q-CL2: when an employee is terminated, their own PENDING memos are cancelled through the engine (reason "end of
 * service"; the waiting approvers are notified by the workflow listeners). Converted / rejected memos are kept, and
 * the issues already created from a problem memo stay open (they concern the company, not the employee).
 * Each cancelled memo is recorded as a DONE clearance item.
 * Each memo in its own transaction, re-checked under the engine's lock.
 */
final readonly class CancelMemosOnTermination
{
    public function __construct(private ApprovalEngine $engine, private ClearanceItems $clearance) {}

    public function handle(EmployeeTerminated $event): void
    {
        $memos = Memo::query()
            ->where('employee_id', $event->employeeId)
            ->where('status', MemoStatus::Pending)
            ->get();

        foreach ($memos as $memo) {
            DB::transaction(function () use ($memo): void {
                $instance = $memo->refresh()->approvalInstance;

                if ($memo->status === MemoStatus::Pending && $instance instanceof ApprovalInstance) {
                    $this->engine->cancel($instance, null, __('memos.cancelled_end_of_service'));
                    $this->clearance->recordDone($memo->employee_id, ClearanceItemKind::Memo, $memo);
                }
            });
        }
    }
}
