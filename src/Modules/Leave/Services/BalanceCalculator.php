<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Models\LeaveType;

/**
 * Balances (R13, R14, E10, D8, D9). balance(type, year, at D) = ledger credits up to D + projected
 * accrual up to D − ALL active request days of that year (pending ones reserve, R13).
 *
 * Accrual (accrual_monthly): month m is usable from its 1st and worth round(entitlement_m / 12, 2),
 * where entitlement_m is the entitlement on the 1st of m. December absorbs rounding: it is worth
 * round(Σ entitlement_m / 12 over the year's eligible months, 2) − the other eligible months (posted
 * amounts where posted). A posted accrual is used as-is; a missing one is projected, so a late job never
 * changes a balance.
 *
 * Eligible months: from the hire month (hired on or before the 15th, else the next month) to the
 * termination month (terminated on or after the 15th, else the month before). With an opening entry
 * (balance at go-live, D9), only months after the opening's month accrue.
 *
 * Grant (annual_grant, sick): the entitlement × eligible months / 12, rounded to the nearest 0.5,
 * usable from max(1 January, hire date). Posted grants are used as-is. An opening replaces the grant.
 *
 * Opening: a reset point for its year. Credits dated on or before it and request days dated on or
 * before it are folded into the opening amount and ignored.
 *
 * Carry-over: the next year's carry_over entries are moved out of this year once its last day is
 * reached, so a closed year ends at 0 (with its forfeit entries).
 *
 * Monthly quota (hourly): the month's quota − active minutes of that month; no ledger, no carry-over.
 *
 * All sums are done in hundredths to avoid float drift.
 */
final readonly class BalanceCalculator
{
    public function __construct(private EntitlementResolver $entitlements) {}

    /**
     * Balance at the date, for the date's year (or $year). Hourly types: the date's month.
     *
     * @param  string|null  $ignoreRequestId  leave out this request's days (re-quoting, shortening)
     */
    public function balance(Employee $employee, LeaveType $type, CarbonImmutable $at, ?int $year = null, ?string $ignoreRequestId = null): Balance
    {
        return match ($type->balance_mode) {
            BalanceMode::MonthlyQuota => $this->monthly($employee, $type, $at, $ignoreRequestId),
            BalanceMode::AccrualMonthly, BalanceMode::AnnualGrant => $this->yearly($employee, $type, $at, $year ?? $at->year, $ignoreRequestId),
            BalanceMode::None => throw new LogicException("Leave type {$type->id} has no balance."),
        };
    }

    /**
     * Amount the accrual job must post for the month, or null when the month is not eligible, is
     * covered by an opening, or is already posted.
     */
    public function accrualDue(Employee $employee, LeaveType $type, int $year, int $month): ?float
    {
        $opening = $this->opening($employee, $type, $year);
        $months = $this->accrualMonths($employee, $year, $opening);

        if (! in_array($month, $months, true)) {
            return null;
        }

        $posted = $this->postedAccruals($employee, $type, $year);

        if (array_key_exists($month, $posted)) {
            return null;
        }

        return $this->fromCents($this->accrualCents($employee, $type, $year, $months, $posted)[$month]);
    }

    /** Amount the grant job must post for the year, or null (not eligible, covered by an opening, already granted). */
    public function grantDue(Employee $employee, LeaveType $type, int $year): ?float
    {
        if ($this->opening($employee, $type, $year) instanceof LeaveBalanceEntry || $this->postedGrant($employee, $type, $year) !== null) {
            return null;
        }

        $months = $this->eligibleMonths($employee, $year);

        return $months === [] ? null : $this->fromCents($this->grantCents($employee, $type, $year, $months));
    }

    /** The date a year's grant becomes usable: 1 January, or the hire date in the hire year. */
    public function grantDate(Employee $employee, int $year): CarbonImmutable
    {
        $january = $this->date($year, 1, 1);
        $hire = CarbonImmutable::parse($employee->hire_date->toDateString());

        return $hire->gt($january) ? $hire : $january;
    }

    /**
     * Months (1–12) of the year in which the employee accrues: hire month if hired on or before the
     * 15th (else the next), to the termination month if terminated on or after the 15th (else the
     * month before).
     *
     * @return list<int>
     */
    public function eligibleMonths(Employee $employee, int $year): array
    {
        $hire = $employee->hire_date;

        if ($hire->year > $year) {
            return [];
        }

        $first = $hire->year === $year ? ($hire->day <= 15 ? $hire->month : $hire->month + 1) : 1;
        $last = 12;
        $terminated = $employee->terminated_at;

        if ($terminated !== null) {
            if ($terminated->year < $year) {
                return [];
            }

            if ($terminated->year === $year) {
                $last = $terminated->day >= 15 ? $terminated->month : $terminated->month - 1;
            }
        }

        return $first > $last ? [] : range($first, $last);
    }

    /**
     * Remaining days of the year before closing it: its balance on 31 December without forfeits and
     * without the carry-over moved to the next year (input of the carry-over job).
     */
    public function remainingBeforeClosing(Employee $employee, LeaveType $type, int $year): float
    {
        return $this->fromCents($this->yearlyCents($employee, $type, $this->date($year, 12, 31), $year, null, closing: false)['available']);
    }

    private function yearly(Employee $employee, LeaveType $type, CarbonImmutable $at, int $year, ?string $ignoreRequestId): Balance
    {
        $at = $this->clampToYear($at, $year);
        $c = $this->yearlyCents($employee, $type, $at, $year, $ignoreRequestId, closing: true);

        return new Balance(
            type: $type,
            year: $year,
            month: null,
            at: $at,
            entitlement: $this->entitlements->amountFor($employee, $type, $at),
            opening: $this->fromCents($c['opening']),
            accrued: $this->fromCents($c['accrued']),
            granted: $this->fromCents($c['granted']),
            carriedOver: $this->fromCents($c['carried_over']),
            forfeited: $this->fromCents($c['forfeited']),
            movedToNextYear: $this->fromCents($c['moved']),
            adjustments: $this->fromCents($c['adjustments']),
            used: $this->fromCents($c['used']),
            reserved: $this->fromCents($c['reserved']),
            available: $this->fromCents($c['available']),
            paidOut: $this->fromCents($c['paid_out']),
        );
    }

    /** @return array{opening: int, accrued: int, granted: int, carried_over: int, forfeited: int, paid_out: int, moved: int, adjustments: int, used: int, reserved: int, available: int} */
    private function yearlyCents(Employee $employee, LeaveType $type, CarbonImmutable $at, int $year, ?string $ignoreRequestId, bool $closing): array
    {
        $opening = $this->opening($employee, $type, $year);

        // An opening dated after the date is not in effect yet.
        if ($opening instanceof LeaveBalanceEntry && $opening->effective_on->gt($at)) {
            $opening = null;
        }

        $cutoff = $opening?->effective_on->toDateString();

        $entries = LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->whereDate('effective_on', '<=', $at->toDateString())
            ->whereNotIn('kind', [LedgerKind::Opening, LedgerKind::Accrual, LedgerKind::Grant])
            ->when($cutoff !== null, fn ($query) => $query->whereDate('effective_on', '>', $cutoff))
            ->get();

        $sum = fn (LedgerKind ...$kinds): int => $entries
            ->filter(fn (LeaveBalanceEntry $e): bool => in_array($e->kind, $kinds, true))
            ->sum(fn (LeaveBalanceEntry $e): int => $this->cents($e->amount));

        $accrued = 0;
        $granted = 0;

        if ($type->balance_mode === BalanceMode::AccrualMonthly) {
            $months = $this->accrualMonths($employee, $year, $opening);
            $posted = $this->postedAccruals($employee, $type, $year);
            $amounts = $this->accrualCents($employee, $type, $year, $months, $posted);

            foreach ($amounts as $month => $amount) {
                if ($month <= $at->month) {
                    $accrued += $amount;
                }
            }
        } elseif ($opening === null) {
            $posted = $this->postedGrant($employee, $type, $year);

            if ($posted instanceof LeaveBalanceEntry) {
                $granted = $posted->effective_on->lte($at) ? $this->cents($posted->amount) : 0;
            } elseif (($months = $this->eligibleMonths($employee, $year)) !== [] && $this->grantDate($employee, $year)->lte($at)) {
                $granted = $this->grantCents($employee, $type, $year, $months);
            }
        }

        $moved = 0;

        if ($closing && $at->month === 12 && $at->day === 31) {
            $moved = (int) LeaveBalanceEntry::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $type->id)
                ->where('year', $year + 1)
                ->where('kind', LedgerKind::CarryOver)
                ->get()
                ->sum(fn (LeaveBalanceEntry $e): int => $this->cents($e->amount));
        }

        [$used, $reserved] = $this->consumption($employee, $type, $ignoreRequestId, fn ($query) => $query
            ->where('year', $year)
            ->when($cutoff !== null, fn ($q) => $q->whereDate('date', '>', $cutoff)));

        $c = [
            'opening' => $opening instanceof LeaveBalanceEntry ? $this->cents($opening->amount) : 0,
            'accrued' => $accrued,
            'granted' => $granted,
            'carried_over' => $sum(LedgerKind::CarryOver),
            'forfeited' => $closing ? -$sum(LedgerKind::CarryOverForfeit) : 0,
            'paid_out' => $closing ? -$sum(LedgerKind::Payout) : 0,
            'moved' => $moved,
            'adjustments' => $sum(LedgerKind::Adjustment, LedgerKind::CorrectionRefund),
            'used' => $used,
            'reserved' => $reserved,
        ];

        $c['available'] = $c['opening'] + $c['accrued'] + $c['granted'] + $c['carried_over'] - $c['forfeited']
            - $c['paid_out'] - $c['moved'] + $c['adjustments'] - $c['used'] - $c['reserved'];

        return $c;
    }

    private function monthly(Employee $employee, LeaveType $type, CarbonImmutable $at, ?string $ignoreRequestId): Balance
    {
        $quota = $this->cents($this->entitlements->amountFor($employee, $type, $at));

        [$used, $reserved] = $this->consumption($employee, $type, $ignoreRequestId, fn ($query) => $query
            ->where('year', $at->year)
            ->where('month', $at->month));

        return new Balance(
            type: $type,
            year: $at->year,
            month: $at->month,
            at: $at,
            entitlement: $this->fromCents($quota),
            opening: 0.0,
            accrued: 0.0,
            granted: 0.0,
            carriedOver: 0.0,
            forfeited: 0.0,
            movedToNextYear: 0.0,
            adjustments: 0.0,
            used: $this->fromCents($used),
            reserved: $this->fromCents($reserved),
            available: $this->fromCents($quota - $used - $reserved),
        );
    }

    /**
     * Active request days of the type: [used (approved, completed), reserved (pending)] in hundredths.
     *
     * @param  callable(Builder<LeaveRequestDay>): mixed  $scope
     * @return array{int, int}
     */
    private function consumption(Employee $employee, LeaveType $type, ?string $ignoreRequestId, callable $scope): array
    {
        $query = LeaveRequestDay::query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_days.leave_request_id')
            ->where('leave_request_days.employee_id', $employee->id)
            ->where('leave_request_days.leave_type_id', $type->id)
            ->where('leave_request_days.is_active', true)
            ->when($ignoreRequestId !== null, fn ($q) => $q->where('leave_request_days.leave_request_id', '!=', $ignoreRequestId));
        $scope($query);

        /** @var Collection<int, object{status: string, total: string|float|int}> $rows */
        $rows = $query->groupBy('leave_requests.status')
            ->selectRaw('leave_requests.status as status, sum(leave_request_days.amount) as total')
            ->toBase()
            ->get();

        $used = 0;
        $reserved = 0;

        foreach ($rows as $row) {
            $amount = $this->cents((float) $row->total);

            if ($row->status === LeaveRequestStatus::Pending->value) {
                $reserved += $amount;
            } else {
                $used += $amount;
            }
        }

        return [$used, $reserved];
    }

    /** @return list<int> eligible months after the opening's month */
    private function accrualMonths(Employee $employee, int $year, ?LeaveBalanceEntry $opening): array
    {
        $months = $this->eligibleMonths($employee, $year);

        if ($opening instanceof LeaveBalanceEntry) {
            $openingMonth = $opening->effective_on->month;
            $months = array_values(array_filter($months, fn (int $m): bool => $m > $openingMonth));
        }

        return $months;
    }

    /**
     * Hundredths per eligible month (posted where posted, December absorbing the rounding).
     *
     * @param  list<int>  $months
     * @param  array<int, int>  $posted  month => posted hundredths
     * @return array<int, int>
     */
    private function accrualCents(Employee $employee, LeaveType $type, int $year, array $months, array $posted): array
    {
        $amounts = [];
        $exactTotal = 0.0;

        foreach ($months as $month) {
            $exact = $this->entitlements->amountFor($employee, $type, $this->date($year, $month, 1)) / 12;
            $exactTotal += $exact;
            $amounts[$month] = $posted[$month] ?? $this->cents($exact);
        }

        if (in_array(12, $months, true) && ! array_key_exists(12, $posted)) {
            $others = array_sum(array_diff_key($amounts, [12 => true]));
            $amounts[12] = $this->cents($exactTotal) - $others;
        }

        return $amounts;
    }

    /** @param  list<int>  $months */
    private function grantCents(Employee $employee, LeaveType $type, int $year, array $months): int
    {
        $entitlement = $this->entitlements->amountFor($employee, $type, $this->grantDate($employee, $year));
        $prorated = $entitlement * count($months) / 12;

        // Nearest 0.5, halves up.
        return $this->cents(floor($prorated * 2 + 0.5 + 1e-9) / 2);
    }

    /** @return array<int, int> month => posted hundredths */
    private function postedAccruals(Employee $employee, LeaveType $type, int $year): array
    {
        $posted = [];

        LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->where('kind', LedgerKind::Accrual)
            ->get()
            ->each(function (LeaveBalanceEntry $entry) use (&$posted): void {
                if ($entry->month !== null) {
                    $posted[$entry->month] = $this->cents($entry->amount);
                }
            });

        return $posted;
    }

    private function postedGrant(Employee $employee, LeaveType $type, int $year): ?LeaveBalanceEntry
    {
        return LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->where('kind', LedgerKind::Grant)
            ->first();
    }

    private function opening(Employee $employee, LeaveType $type, int $year): ?LeaveBalanceEntry
    {
        return LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->where('kind', LedgerKind::Opening)
            ->first();
    }

    private function clampToYear(CarbonImmutable $at, int $year): CarbonImmutable
    {
        $at = $at->startOfDay();
        $first = $this->date($year, 1, 1);
        $last = $this->date($year, 12, 31);

        return $at->lt($first) ? $first : ($at->gt($last) ? $last : $at);
    }

    private function date(int $year, int $month, int $day): CarbonImmutable
    {
        return CarbonImmutable::parse(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    private function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private function fromCents(int $cents): float
    {
        return $cents / 100;
    }
}
