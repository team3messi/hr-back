<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Leave\Actions\AdjustBalance;
use Modules\Leave\Actions\RunMonthlyAccrual;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\EntitlementResolver;

/**
 * V53: annual leave accrues exactly 2 days a month (24 a year) for every eligible employment type, for the whole
 * of 2026. The default entitlements of 21 become 24 (an employee's own override is left as HR set it). The
 * 2026 months already posted at 1.75 get the difference as one audited adjustment per employee, so the year
 * adds up to 2 per month; later months accrue 2 on their own.
 */
return new class extends Migration
{
    private const int YEAR = 2026;

    public function up(): void
    {
        $type = LeaveType::query()->where('code', 'annual')->first();

        if ($type === null) {
            return;
        }

        // Post every month due so far at the old rate first, so the correction below sees all of them.
        app(RunMonthlyAccrual::class)->handle(CarbonImmutable::today());

        DB::table('leave_entitlement_defaults')
            ->where('leave_type_id', $type->id)
            ->where('amount', 21)
            ->update(['amount' => 24, 'updated_at' => now()]);

        $resolver = app(EntitlementResolver::class);
        $adjust = app(AdjustBalance::class);

        $employeeIds = LeaveBalanceEntry::query()
            ->where('leave_type_id', $type->id)
            ->where('year', self::YEAR)
            ->where('kind', LedgerKind::Accrual)
            ->distinct()
            ->pluck('employee_id');

        foreach ($employeeIds as $employeeId) {
            $employee = Employee::withTrashed()->whereKey($employeeId)->first();

            if ($employee === null) {
                continue;
            }

            $entries = LeaveBalanceEntry::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $type->id)
                ->where('year', self::YEAR)
                ->where('kind', LedgerKind::Accrual)
                ->get();

            $posted = 0;
            $exact = 0.0;
            $target = 0;

            foreach ($entries as $entry) {
                $posted += (int) round($entry->amount * 100);
                $monthly = $resolver->amountFor($employee, $type, CarbonImmutable::parse(sprintf('%04d-%02d-01', self::YEAR, (int) $entry->month))) / 12;
                $exact += $monthly;
                $target += (int) round($monthly * 100);
            }

            // December absorbs the rounding, as in the monthly accrual.
            if ($entries->contains(fn (LeaveBalanceEntry $e): bool => (int) $e->month === 12)) {
                $target = (int) round($exact * 100);
            }

            $difference = $target - $posted;

            if ($difference <= 0) {
                continue;
            }

            $hire = CarbonImmutable::parse($employee->hire_date->toDateString());
            $on = CarbonImmutable::parse(self::YEAR.'-12-01');

            $adjust->handle(
                $employee,
                $type,
                $difference / 100,
                'V53: تصحيح الإجازة الاعتيادية لسنة 2026 إلى يومين لكل شهر',
                $hire->gt($on) ? $hire : $on,
                null,
            );
        }
    }

    public function down(): void
    {
        // Data correction: not reversed.
    }
};
