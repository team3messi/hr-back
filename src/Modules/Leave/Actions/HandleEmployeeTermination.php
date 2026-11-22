<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Services\LeaveLock;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * E6: when an employee is terminated, their pending requests and the approved leave starting after the
 * termination date are cancelled through the engine (approvers notified by the Workflow listeners); approved
 * leave spanning the termination date is shortened to it (the days after are refunded).
 */
final readonly class HandleEmployeeTermination
{
    public function __construct(
        private LeaveLock $lock,
        private ApprovalEngine $engine,
        private ShortenLeaveRequest $shorten,
        private AuditLogger $audit,
        private ClearanceItems $clearance,
    ) {}

    public function handle(string $employeeId, CarbonImmutable $terminatedAt): void
    {
        $requests = LeaveRequest::query()
            ->where('employee_id', $employeeId)
            ->where(fn ($q) => $q
                ->where('status', LeaveRequestStatus::Pending)
                ->orWhere(fn ($approved) => $approved
                    ->where('status', LeaveRequestStatus::Approved)
                    ->whereDate('ends_on', '>', $terminatedAt->toDateString())))
            ->orderBy('starts_on')
            ->get();

        foreach ($requests as $request) {
            if ($request->status === LeaveRequestStatus::Approved && ! $request->starts_on->gt($terminatedAt)) {
                $this->shorten->handle($request, $terminatedAt, null);

                continue;
            }

            DB::transaction(function () use ($request): void {
                $this->lock->forEmployee($request->employee_id);
                $request->refresh();
                $instance = $request->approvalInstance;

                if ($instance instanceof ApprovalInstance) {
                    $this->engine->cancel($instance, null, __('leave.cancelled_terminated'));
                    $this->clearance->recordDone($request->employee_id, ClearanceItemKind::LeaveRequest, $request); // Q-CL2
                } elseif (in_array($request->status, [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved], true)) {
                    $old = $request->status->value;
                    $request->forceFill(['status' => LeaveRequestStatus::Cancelled])->save();
                    $refunded = $request->refundDays();

                    // P-A02: recorded leave has no timeline; the system cancellation is audited on the leave itself.
                    $this->audit->record(AuditAction::Updated, $request, old: ['status' => $old], new: ['status' => LeaveRequestStatus::Cancelled->value], meta: [
                        'operation' => 'leave_cancelled',
                        'reason' => __('leave.cancelled_terminated'),
                        'days' => array_map(fn (LeaveRequestDay $day): string => $day->date->toDateString(), $refunded),
                    ]);
                    $this->clearance->recordDone($request->employee_id, ClearanceItemKind::LeaveRequest, $request); // Q-CL2
                }
            });
        }
    }
}
