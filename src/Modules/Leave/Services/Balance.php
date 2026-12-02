<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Modules\Leave\Models\LeaveType;

/**
 * An employee's balance of one leave type at a date (days, or minutes for hourly leave).
 *
 * available = opening + accrued + granted + carried_over − forfeited − moved_to_next_year
 *             + adjustments − used − reserved
 *
 * For hourly leave (monthly quota) only entitlement, used, reserved and available are relevant, and
 * $month is set.
 */
final readonly class Balance
{
    public function __construct(
        public LeaveType $type,
        public int $year,
        public ?int $month,
        public CarbonImmutable $at,
        /** Annual entitlement in effect (days), or the month's quota (minutes). */
        public float $entitlement,
        public float $opening,
        /** Posted plus projected monthly accruals usable at the date. */
        public float $accrued,
        public float $granted,
        public float $carriedOver,
        public float $forfeited,
        public float $movedToNextYear,
        /** Manual adjustments and correction refunds (signed). */
        public float $adjustments,
        /** Days of approved and completed requests. */
        public float $used,
        /** Days of pending requests (they reserve balance, R13). */
        public float $reserved,
        public float $available,
        /** V53: days of the closed year taken as a payout (pending or approved). */
        public float $paidOut = 0.0,
    ) {}
}
