<?php

declare(strict_types=1);

namespace Modules\Employees\Enums;

/**
 * Also used as the contract type (agreed: contract type = employment type).
 */
enum EmploymentType: string
{
    case Permanent = 'permanent';
    case FixedTerm = 'fixed_term';
    case PartTime = 'part_time';
    case Trainee = 'trainee';

    /** Contracts of these types must have an end date. */
    public function requiresEndDate(): bool
    {
        return match ($this) {
            self::FixedTerm, self::Trainee => true,
            self::Permanent, self::PartTime => false,
        };
    }
}
