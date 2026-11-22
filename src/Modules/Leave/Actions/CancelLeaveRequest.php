<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Events\LeaveCancelled;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Services\LeaveLock;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * Cancels APPROVED leave before its first day (R16): every day is refunded and HR is notified
 * (LeaveCancelled). Through the engine for normal requests; HR-recorded leave (no approval instance) is
 * cancelled here. Pending requests are withdrawn instead. Who may cancel is checked by the policy.
 */
final readonly class CancelLeaveRequest
{
    public function __construct(
        private LeaveLock $lock,
        private ApprovalEngine $engine,
        private AuditLogger $audit,
    ) {}

    public function handle(LeaveRequest $request, User $user, ?string $reason): LeaveRequest
    {
        DB::transaction(function () use ($request, $user, $reason): void {
            $this->lock->forEmployee($request->employee_id);
            $request->refresh();

            if ($request->status !== LeaveRequestStatus::Approved) {
                throw ValidationException::withMessages(['request' => __('leave.cancel_approved_only')]);
            }

            if (! CarbonImmutable::today()->lt($request->starts_on)) {
                throw ValidationException::withMessages(['request' => __('leave.cancel_after_start')]);
            }

            $instance = $request->approvalInstance;

            if ($instance instanceof ApprovalInstance) {
                $this->engine->cancel($instance, $user, $reason);
            } else {
                $request->forceFill(['status' => LeaveRequestStatus::Cancelled])->save();
                $refunded = $request->refundDays();

                // P-A02: HR-recorded leave has no approval timeline, so the cancellation is audited here (actor, reason, days).
                $this->audit->record(AuditAction::Updated, $request, old: ['status' => LeaveRequestStatus::Approved->value], new: ['status' => LeaveRequestStatus::Cancelled->value], meta: [
                    'operation' => 'leave_cancelled',
                    'reason' => $reason,
                    'days' => array_map(fn (LeaveRequestDay $day): string => $day->date->toDateString(), $refunded),
                ], actorUserId: $user->id);
            }

            $id = $request->id;
            $by = $user->id;
            DB::afterCommit(fn () => Event::dispatch(new LeaveCancelled($id, $by)));
        });

        return $request->refresh()->load(ShowLeaveRequest::RELATIONS);
    }
}
