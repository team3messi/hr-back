<?php

declare(strict_types=1);

namespace Modules\Letters\Enums;

/**
 * G4: recommended (by a manager) → recorded (HR; the employee may respond) → awaiting_proposal → proposed →
 * approved | rejected → informed; or recommended → dismissed (HR, owner decision).
 */
enum WarningStatus: string
{
    case Recommended = 'recommended';
    case Recorded = 'recorded';
    case AwaitingProposal = 'awaiting_proposal';
    case Proposed = 'proposed';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Informed = 'informed';
    case Dismissed = 'dismissed'; // HR dismissed a manager's recommendation before recording it (the employee never knows)
}
