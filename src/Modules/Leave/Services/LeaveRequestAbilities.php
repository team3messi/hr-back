<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;

/**
 * F3 (Phase 10): what the viewer may do on a leave request NOW, from the same policy methods the endpoints use plus each
 * action's state rule (a flag never depends on the request body; M-3). true ⇔ the route would answer 2xx.
 */
final class LeaveRequestAbilities
{
    /** @return array{withdraw: bool, cancel: bool, shorten: bool, attachments: bool} */
    public static function for(?User $viewer, LeaveRequest $leave): array
    {
        if (! $viewer instanceof User) {
            return ['withdraw' => false, 'cancel' => false, 'shorten' => false, 'attachments' => false];
        }

        $gate = Gate::forUser($viewer);
        $today = CarbonImmutable::today();

        return [
            // WithdrawLeaveRequest: pending, on the approval engine.
            'withdraw' => $leave->isPending() && $leave->approvalInstance !== null && $gate->allows('withdraw', $leave),
            // CancelLeaveRequest: approved and not started yet.
            'cancel' => $leave->status === LeaveRequestStatus::Approved && $today->lt($leave->starts_on) && $gate->allows('cancel', $leave),
            // ShortenLeaveRequest: approved / completed day leave, with a possible new end (≥ start, ≥ yesterday: H-21, < end).
            'shorten' => in_array($leave->status, [LeaveRequestStatus::Approved, LeaveRequestStatus::Completed], true)
                && ! $leave->leaveType->isHourly()
                && CarbonImmutable::instance($leave->starts_on)->max($today->subDay())->lt($leave->ends_on)
                && $gate->allows('shorten', $leave),
            // AddLeaveAttachment: pending or approved.
            'attachments' => in_array($leave->status, [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved], true) && $gate->allows('attach', $leave),
        ];
    }
}
