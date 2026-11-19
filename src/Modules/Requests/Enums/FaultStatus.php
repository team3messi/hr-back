<?php

declare(strict_types=1);

namespace Modules\Requests\Enums;

/**
 * Fault report status (D10). Allowed moves: open → in_progress; open or in_progress → resolved or
 * closed_not_fault. resolved and closed_not_fault are final (the reporter cannot reopen, E11).
 */
enum FaultStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case ClosedNotFault = 'closed_not_fault';

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Open => [self::InProgress, self::Resolved, self::ClosedNotFault],
            self::InProgress => [self::Resolved, self::ClosedNotFault],
            self::Resolved, self::ClosedNotFault => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->allowedNext(), true);
    }

    public function isFinal(): bool
    {
        return $this->allowedNext() === [];
    }

    /** Lang key of the status label. */
    public function labelKey(): string
    {
        return 'requests.fault_status.'.$this->value;
    }
}
