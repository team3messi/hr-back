<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Enums\PayoutStatus;
use Modules\Leave\Enums\YearEndChoice;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\LeaveLock;

/**
 * leave:carry-over (1 January 00:30, re-runnable). Closes $year for active accrual_monthly types with a
 * carry_over_max, so the closed year ends at 0 (R6, R7, E10, V53):
 *
 * - V53: the remaining days follow the employee's year-end choice (LeaveYearEndChoice). Carry over → as below.
 *   Payout, or no choice → the whole remainder is a payout (payout entry in $year, 31 December) waiting for HR;
 *   a rejected payout is carried over instead; an approved one keeps its days.
 * - What is not paid out carries into $year + 1 up to carry_over_max (carry_over entry); the rest is forfeited
 *   (carry_over_forfeit entry in $year).
 *
 * Re-runs post only the difference with what is already posted (corrections, e.g. after old-year
 * leave was cancelled). Employees terminated before the new year are skipped.
 */
final readonly class RunCarryOver
{
    public function __construct(
        private BalanceCalculator $balances,
        private LeaveLock $lock,
    ) {}

    /** @return int number of entries posted */
    public function handle(int $year): int
    {
        $types = LeaveType::query()
            ->where('balance_mode', BalanceMode::AccrualMonthly)
            ->where('is_active', true)
            ->whereNotNull('carry_over_max')
            ->get();

        if ($types->isEmpty()) {
            return 0;
        }

        $posted = 0;

        Employee::query()
            ->whereDate('hire_date', '<=', "{$year}-12-31")
            ->where(fn ($query) => $query->whereNull('terminated_at')->orWhereDate('terminated_at', '>', "{$year}-12-31"))
            ->orderBy('id')
            ->chunkById(100, function ($employees) use ($types, $year, &$posted): void {
                foreach ($employees as $employee) {
                    $posted += $this->closeEmployee($employee, $year, $types);
                }
            });

        return $posted;
    }

    /**
     * Closes (again) one employee's $year, e.g. after HR decided a payout. Returns the entries posted.
     *
     * @param  iterable<LeaveType>|null  $types  default: every type this job closes
     */
    public function closeEmployee(Employee $employee, int $year, ?iterable $types = null): int
    {
        $types ??= LeaveType::query()
            ->where('balance_mode', BalanceMode::AccrualMonthly)
            ->where('is_active', true)
            ->whereNotNull('carry_over_max')
            ->get();

        return DB::transaction(function () use ($employee, $types, $year): int {
            $this->lock->forEmployee($employee->id);
            $count = 0;

            foreach ($types as $type) {
                $count += $this->close($employee, $type, $year);
            }

            return $count;
        });
    }

    private function close(Employee $employee, LeaveType $type, int $year): int
    {
        $remaining = max(0, $this->cents($this->balances->remainingBeforeClosing($employee, $type, $year)));
        $targetPayout = $this->payoutTarget($employee, $type, $year, $remaining);
        $max = $this->cents($type->carry_over_max ?? 0.0);
        $left = max(0, $remaining - $targetPayout);
        $targetCarry = max(0, min($left, $max));
        $targetForfeit = max(0, $left - $targetCarry);

        $postedPayout = -$this->postedCents($employee, $type, $year, LedgerKind::Payout);
        $postedCarry = $this->postedCents($employee, $type, $year + 1, LedgerKind::CarryOver);
        $postedForfeit = -$this->postedCents($employee, $type, $year, LedgerKind::CarryOverForfeit);
        $correction = $postedCarry !== 0 || $postedForfeit !== 0 || $postedPayout !== 0;
        $count = 0;

        if ($targetPayout !== $postedPayout) {
            $this->post($employee, $type, $year, LedgerKind::Payout, -($targetPayout - $postedPayout), $year.'-12-31', $correction);
            $count++;
        }

        if ($targetCarry !== $postedCarry) {
            $this->post($employee, $type, $year + 1, LedgerKind::CarryOver, $targetCarry - $postedCarry, ($year + 1).'-01-01', $correction);
            $count++;
        }

        if ($targetForfeit !== $postedForfeit) {
            $this->post($employee, $type, $year, LedgerKind::CarryOverForfeit, -($targetForfeit - $postedForfeit), $year.'-12-31', $correction);
            $count++;
        }

        return $count;
    }

    /**
     * V53: hundredths of the remaining $remaining to pay out, recording the payout row (a year closed without a
     * choice becomes a payout). Carry-over choice or rejected payout: 0; approved: its days, frozen.
     */
    private function payoutTarget(Employee $employee, LeaveType $type, int $year, int $remaining): int
    {
        $choice = LeaveYearEndChoice::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();

        if ($choice?->choice === YearEndChoice::CarryOver || $choice?->status === PayoutStatus::Rejected) {
            return 0;
        }

        if ($choice?->status === PayoutStatus::Approved) {
            return min($remaining, $this->cents($choice->days ?? 0.0));
        }

        $days = $remaining / 100;

        if ($choice === null) {
            if ($remaining === 0) {
                return 0;
            }

            LeaveYearEndChoice::query()->create([
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'year' => $year,
                'choice' => YearEndChoice::Payout,
                'days' => $days,
                'status' => PayoutStatus::Pending,
            ]);

            return $remaining;
        }

        // A payout chosen in December, or still waiting for HR: follows the remaining balance.
        $status = $remaining === 0 ? null : PayoutStatus::Pending;

        if ($choice->days !== $days || $choice->status !== $status) {
            $choice->update(['days' => $days, 'status' => $status]);
        }

        return $remaining;
    }

    private function post(Employee $employee, LeaveType $type, int $year, LedgerKind $kind, int $cents, string $effectiveOn, bool $correction): void
    {
        LeaveBalanceEntry::query()->create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'year' => $year,
            'month' => null,
            'kind' => $kind,
            'amount' => $cents / 100,
            'effective_on' => $effectiveOn,
            'reason' => $correction ? 'correction' : null,
        ]);
    }

    private function postedCents(Employee $employee, LeaveType $type, int $year, LedgerKind $kind): int
    {
        return (int) LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->where('kind', $kind)
            ->get()
            ->sum(fn (LeaveBalanceEntry $e): int => $this->cents($e->amount));
    }

    private function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
