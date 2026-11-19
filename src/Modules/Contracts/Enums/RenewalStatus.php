<?php

declare(strict_types=1);

namespace Modules\Contracts\Enums;

/** §14: alert → HR recommendation → Administration decision (5 working days from the alert) → employee informed. */
enum RenewalStatus: string
{
    case AwaitingRecommendation = 'awaiting_recommendation';
    case AwaitingDecision = 'awaiting_decision';
    case Decided = 'decided';
    case Informed = 'informed';
    case Cancelled = 'cancelled';
}
