<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** Complaint levels, from the least to the most restricted (a level can be raised, never lowered). */
enum ComplaintLevel: string
{
    /** Normal (عادية): the department manager first, then HR (Administration & HR). */
    case Normal = 'normal';

    /** Confidential (سرية): HR (Administration & HR), bypassing the department manager. */
    case Confidential = 'confidential';

    /** Very confidential (سرية جداً): the CEO alone (+ the CEO's recorded delegates). */
    case VeryConfidential = 'very_confidential';

    /** Against the CEO (or the CEO's office), V2: the Deputy CEO alone, hidden from the CEO and HR. */
    case CeoAccused = 'ceo_accused';

    public function rank(): int
    {
        return match ($this) {
            self::Normal => 0,
            self::Confidential => 1,
            self::VeryConfidential => 2,
            self::CeoAccused => 3,
        };
    }

    public function isAbove(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    public static function strictest(self ...$levels): self
    {
        $strictest = self::Normal;

        foreach ($levels as $level) {
            $strictest = $level->isAbove($strictest) ? $level : $strictest;
        }

        return $strictest;
    }

    /** The channel a complaint of this level is handled in (normal starts with the department manager). */
    public function initialChannel(): ComplaintChannel
    {
        return match ($this) {
            self::Normal => ComplaintChannel::DepartmentManager,
            self::Confidential => ComplaintChannel::Hr,
            self::VeryConfidential => ComplaintChannel::Ceo,
            self::CeoAccused => ComplaintChannel::DeputyCeo,
        };
    }
}
