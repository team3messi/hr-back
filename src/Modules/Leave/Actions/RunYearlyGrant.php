<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\LeaveLock;

/**
 * leave:grant-yearly (daily). Posts the current year's grant of every active annual_grant type (sick)
 * once its date is reached (1 January, or the hire date for new hires, pro-rated by eligible months to
 * the nearest 0.5). Idempotent: an employee who already has the grant, or an opening that year, is
 * skipped; run daily it also catches up new hires.
 */
final readonly class RunYearlyGrant
{
    public function __construct(
        private BalanceCalculator $balances,
        private LeaveLock $lock,
    ) {}

    /** @return int number of grants posted */
    public function handle(CarbonImmutable $today): int
    {
        $types = LeaveType::query()->where('balance_mode', BalanceMode::AnnualGrant)->where('is_active', true)->get();

        if ($types->isEmpty()) {
            return 0;
        }

        $year = $today->year;
        $posted = 0;

        Employee::query()
            ->whereDate('hire_date', '<=', $today->toDateString())
            ->where(fn ($query) => $query->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', "{$year}-01-01"))
            ->orderBy('id')
            ->chunkById(100, function ($employees) use ($types, $year, $today, &$posted): void {
                foreach ($employees as $employee) {
                    $posted += DB::transaction(function () use ($employee, $types, $year, $today): int {
                        $this->lock->forEmployee($employee->id);
                        $count = 0;

                        foreach ($types as $type) {
                            $amount = $this->balances->grantDue($employee, $type, $year);
                            $date = $this->balances->grantDate($employee, $year);

                            if ($amount === null || $date->gt($today)) {
                                continue;
                            }

                            LeaveBalanceEntry::query()->create([
                                'employee_id' => $employee->id,
                                'leave_type_id' => $type->id,
                                'year' => $year,
                                'month' => null,
                                'kind' => LedgerKind::Grant,
                                'amount' => $amount,
                                'effective_on' => $date->toDateString(),
                            ]);
                            $count++;
                        }

                        return $count;
                    });
                }
            });

        return $posted;
    }
}
