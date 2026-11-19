<?php

declare(strict_types=1);

namespace Modules\Memos\Enums;

/** open → in_progress; open or in_progress → resolved | closed (final, decision #18). */
enum IssueStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::Open => in_array($to, [self::InProgress, self::Resolved, self::Closed], true),
            self::InProgress => in_array($to, [self::Resolved, self::Closed], true),
            self::Resolved, self::Closed => false,
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Resolved || $this === self::Closed;
    }
}
