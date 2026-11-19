<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Modules\Employees\Models\Employee;
use Modules\Leave\Models\LeaveType;

/**
 * Result of a quote: what the leave counts and, per calendar year (per month for hourly leave), the
 * balance before and after. $balances is null for types without a balance.
 */
final readonly class LeaveQuote
{
    /** @param  list<array{year: int, month: int|null, at: CarbonImmutable, before: float, after: float, sufficient: bool}>|null  $balances */
    public function __construct(
        public Employee $employee,
        public LeaveType $type,
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
        public LeaveSpec $spec,
        public LeaveCount $count,
        public ?array $balances,
        public bool $attachmentRequired,
    ) {}

    /** True when every balance segment stays at or above 0 (or the type has no balance). */
    public function sufficient(): bool
    {
        foreach ($this->balances ?? [] as $segment) {
            if (! $segment['sufficient']) {
                return false;
            }
        }

        return true;
    }
}
