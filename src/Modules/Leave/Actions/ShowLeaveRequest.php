<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Modules\Leave\Models\LeaveRequest;

final class ShowLeaveRequest
{
    /** Relations of the detail view. */
    public const array RELATIONS = [
        'employee.department',
        'leaveType',
        'submittedBy',
        'days',
        'attachments',
        'approvalInstance.submitter',
        'approvalInstance.steps.assignedEmployee',
        'approvalInstance.steps.decidedBy',
        'approvalInstance.steps.onBehalfOf',
        'approvalInstance.events.actor',
    ];

    public function handle(LeaveRequest $request): LeaveRequest
    {
        return $request->load(self::RELATIONS);
    }
}
