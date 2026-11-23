<?php

declare(strict_types=1);

namespace Modules\Recruitment\Enums;

/** R1–R2: a candidate's stage (HR moves it; the hiring head never does). */
enum CandidateStage: string
{
    case New = 'new';
    case Interview = 'interview';
    case Accepted = 'accepted';
    case Rejected = 'rejected';

    /**
     * Q1 (decision, 2026-11-23): new → interview | rejected; interview → interview (rescheduled) | accepted | rejected;
     * accepted → rejected; rejected is final; never back to new.
     */
    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::New => in_array($to, [self::Interview, self::Rejected], true),
            self::Interview => in_array($to, [self::Interview, self::Accepted, self::Rejected], true),
            self::Accepted => $to === self::Rejected,
            self::Rejected => false,
        };
    }
}
