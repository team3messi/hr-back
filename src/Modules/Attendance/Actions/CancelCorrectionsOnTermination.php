<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * E6: when an employee is terminated, their PENDING fingerprint corrections are cancelled through the engine
 * (reason "terminated"; the requester side and the waiting approvers are notified by the workflow listeners).
 * Each correction in its own transaction, re-checked under the engine's lock; approved ones are kept.
 */
final readonly class CancelCorrectionsOnTermination
{
    public function __construct(private ApprovalEngine $engine, private ClearanceItems $clearance) {}

    public function handle(EmployeeTerminated $event): void
    {
        $corrections = FingerprintCorrection::query()
            ->where('employee_id', $event->employeeId)
            ->where('status', CorrectionStatus::Pending)
            ->get();

        foreach ($corrections as $correction) {
            DB::transaction(function () use ($correction): void {
                $instance = $correction->refresh()->approvalInstance;

                if ($correction->status === CorrectionStatus::Pending && $instance instanceof ApprovalInstance) {
                    $this->engine->cancel($instance, null, __('attendance_corrections.cancelled_terminated'));
                    $this->clearance->recordDone($correction->employee_id, ClearanceItemKind::FingerprintCorrection, $correction); // Q-CL2
                }
            });
        }
    }
}
