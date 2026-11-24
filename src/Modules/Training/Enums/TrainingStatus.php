<?php

declare(strict_types=1);

namespace Modules\Training\Enums;

/** T1 / T3: a submission is under review until HR approves or rejects it; the employee may withdraw it meanwhile. */
enum TrainingStatus: string
{
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
}
