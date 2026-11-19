<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveRequest;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * Withdraws a PENDING request (R16) through the engine (pending-only, checked under the instance lock, so a
 * decision made at the same moment wins). onCancelled refunds every day.
 */
final readonly class WithdrawLeaveRequest
{
    public function __construct(private ApprovalEngine $engine) {}

    public function handle(LeaveRequest $request, User $user, ?string $reason): LeaveRequest
    {
        $instance = $request->approvalInstance;

        if (! $request->isPending() || ! $instance instanceof ApprovalInstance) {
            throw ValidationException::withMessages(['request' => __('leave.not_pending')]);
        }

        $this->engine->withdraw($instance, $user, $reason);

        return $request->refresh()->load(ShowLeaveRequest::RELATIONS);
    }
}
