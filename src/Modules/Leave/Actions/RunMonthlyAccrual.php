<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\LeaveLock;

/**
 * leave:accrue-monthly (1st of each month). Posts every due monthly accrual of active accrual_monthly
 * types from January of the previous year up to the current month: catches up missed runs, never posts
 * twice (checked under the employee's leave lock, backed by a unique index), skips months outside the
 * employee's eligible months (hire / termination 15th rules, E6) and months covered by an opening.
 */
final readonly class RunMonthlyAccrual
{
    public function __construct(
        private BalanceCalculator $balances,
        private LeaveLock $lock,
    ) {}

    /** @return int number of entries posted */
    public function handle(CarbonImmutable $today): int
    {
        $types = LeaveType::query()->where('balance_mode', BalanceMode::AccrualMonthly)->where('is_active', true)->get();

        if ($types->isEmpty()) {
            return 0;
        }

        $from = CarbonImmutable::parse(($today->year - 1).'-01-01');
        $posted = 0;

        Employee::query()
            ->whereDate('hire_date', '<=', $today->toDateString())
            ->where(fn ($query) => $query->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', $from->toDateString()))
            ->orderBy('id')
            ->chunkById(100, function ($employees) use ($types, $today, &$posted): void {
                foreach ($employees as $employee) {
                    $posted += $this->forEmployee($employee, $types, $today);
                }
            });

        return $posted;
    }

    /** @param  Collection<int, LeaveType>  $types */
    private function forEmployee(Employee $employee, Collection $types, CarbonImmutable $today): int
    {
        return DB::transaction(function () use ($employee, $types, $today): int {
            $this->lock->forEmployee($employee->id);
            $posted = 0;

            foreach ($types as $type) {
                foreach ([$today->year - 1, $today->year] as $year) {
                    $lastMonth = $year < $today->year ? 12 : $today->month;

                    // Ascending, so December's rounding sees the months posted before it.
                    for ($month = 1; $month <= $lastMonth; $month++) {
                        $amount = $this->balances->accrualDue($employee, $type, $year, $month);

                        if ($amount === null || $amount === 0.0) {
                            continue;
                        }

                        LeaveBalanceEntry::query()->create([
                            'employee_id' => $employee->id,
                            'leave_type_id' => $type->id,
                            'year' => $year,
                            'month' => $month,
                            'kind' => LedgerKind::Accrual,
                            'amount' => $amount,
                            'effective_on' => sprintf('%04d-%02d-01', $year, $month),
                        ]);
                        $posted++;
                    }
                }
            }

            return $posted;
        });
    }
}
