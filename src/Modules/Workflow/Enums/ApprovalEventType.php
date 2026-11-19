<?php

declare(strict_types=1);

namespace Modules\Workflow\Enums;

enum ApprovalEventType: string
{
    case Submitted = 'submitted';
    case SubmittedOnBehalf = 'submitted_on_behalf';
    case Assigned = 'assigned';
    case Rerouted = 'rerouted';
    case Reminded = 'reminded';
    case Escalated = 'escalated';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Skipped = 'skipped';
    case Cancelled = 'cancelled';
    case Shortened = 'shortened';
    case Completed = 'completed';
}
