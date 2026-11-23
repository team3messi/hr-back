<?php

declare(strict_types=1);

namespace Modules\Recruitment\Enums;

/** R8: the rejection reason category (kept by the purge; the free-text note is not). */
enum RejectionReason: string
{
    case Qualifications = 'qualifications';
    case Experience = 'experience';
    case SalaryExpectation = 'salary_expectation';
    case PositionFilled = 'position_filled';
    case Withdrew = 'withdrew';
    case Other = 'other';
}
