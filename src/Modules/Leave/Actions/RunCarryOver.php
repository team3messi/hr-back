<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\LeaveLock;

/**
 * leave:carry-over (1 January 00:30, re-runnable). Closes $year for active accrual_monthly types with a
 * carry_over_max: carries min(remaining, carry_over_max) into $year + 1 (carry_over entry) and forfeits
 * the rest (carry_over_forfeit entry in $year), so the closed year ends at 0 (R6, R7, E10).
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
                    $posted += DB::transaction(function () use ($employee, $types, $year): int {
                        $this->lock->forEmployee($employee->id);
                        $count = 0;

                        foreach ($types as $type) {
                            $count += $this->close($employee, $type, $year);
                        }

                        return $count;
                    });
                }
            });

        return $posted;
    }

    private function close(Employee $employee, LeaveType $type, int $year): int
    {
        $remaining = $this->cents($this->balances->remainingBeforeClosing($employee, $type, $year));
        $max = $this->cents($type->carry_over_max ?? 0.0);
        $targetCarry = max(0, min($remaining, $max));
        $targetForfeit = max(0, $remaining - $targetCarry);

        $postedCarry = $this->postedCents($employee, $type, $year + 1, LedgerKind::CarryOver);
        $postedForfeit = -$this->postedCents($employee, $type, $year, LedgerKind::CarryOverForfeit);
        $count = 0;

        if ($targetCarry !== $postedCarry) {
            $this->post($employee, $type, $year + 1, LedgerKind::CarryOver, $targetCarry - $postedCarry, ($year + 1).'-01-01', $postedCarry !== 0 || $postedForfeit !== 0);
            $count++;
        }

        if ($targetForfeit !== $postedForfeit) {
            $this->post($employee, $type, $year, LedgerKind::CarryOverForfeit, -($targetForfeit - $postedForfeit), $year.'-12-31', $postedCarry !== 0 || $postedForfeit !== 0);
            $count++;
        }

        return $count;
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
