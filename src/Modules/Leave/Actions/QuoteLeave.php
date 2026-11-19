<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Modules\Employees\Models\Employee;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\LeaveQuote;
use Modules\Leave\Services\LeaveRules;
use Modules\Leave\Services\LeaveSpec;

/**
 * Dry run of a leave request (nothing is written): checks every rule (LeaveRules, 422 on failure),
 * counts the days / minutes and computes the balance before and after. The balance is checked "as
 * earned by the leave date" (R14): per calendar year, at that year's first counted day; hourly leave
 * against its month's quota. An insufficient balance is reported (sufficient = false), not rejected.
 */
final readonly class QuoteLeave
{
    public function __construct(
        private LeaveRules $rules,
        private BalanceCalculator $balances,
    ) {}

    public function handle(Employee $employee, LeaveType $type, LeaveSpec $spec, bool $anyDate, ?string $ignoreRequestId = null): LeaveQuote
    {
        $count = $this->rules->check($employee, $type, $spec, $anyDate, $ignoreRequestId);
        $balances = null;

        if ($type->hasBalance()) {
            $balances = [];

            $segments = [];

            foreach ($count->days as $day) {
                $segments[$day->date->year] ??= ['first' => $day, 'total' => 0.0];
                $segments[$day->date->year]['total'] += $day->amount;
            }

            ksort($segments);

            foreach ($segments as $year => $segment) {
                $balance = $this->balances->balance($employee, $type, $segment['first']->date, $year, $ignoreRequestId);
                $after = round($balance->available - $segment['total'], 2);

                $balances[] = [
                    'year' => $year,
                    'month' => $balance->month,
                    'at' => $segment['first']->date,
                    'before' => $balance->available,
                    'after' => $after,
                    'sufficient' => $after >= 0,
                ];
            }
        }

        $threshold = $type->attachment_required_over;

        return new LeaveQuote(
            employee: $employee,
            type: $type,
            startsOn: $spec->startsOn->startOfDay(),
            endsOn: $this->rules->endDate($type, $spec),
            spec: $spec,
            count: $count,
            balances: $balances,
            attachmentRequired: $threshold !== null && $count->total > $threshold,
        );
    }
}
