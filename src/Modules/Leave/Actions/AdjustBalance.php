<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\LeaveLock;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Manual balance adjustment (+/−) with a required reason (D9), audited as balance_adjusted and shown in
 * the balance history. Only accrual_monthly and annual_grant types. A negative adjustment may not
 * take the balance below 0 (R13): checked at the adjustment date and at the end of its year, under
 * the employee's leave lock.
 */
final readonly class AdjustBalance
{
    public function __construct(
        private LeaveLock $lock,
        private BalanceCalculator $balances,
        private AuditLogger $audit,
    ) {}

    public function handle(Employee $employee, LeaveType $type, float $amount, string $reason, CarbonImmutable $effectiveOn, ?string $actorUserId): LeaveBalanceEntry
    {
        if (! in_array($type->balance_mode, [BalanceMode::AccrualMonthly, BalanceMode::AnnualGrant], true)) {
            throw ValidationException::withMessages(['leave_type_id' => __('leave.adjustment_not_allowed')]);
        }

        if ($effectiveOn->lt($employee->hire_date)) {
            throw ValidationException::withMessages(['effective_on' => __('leave.before_hire_date', ['date' => $employee->hire_date->toDateString()])]);
        }

        return DB::transaction(function () use ($employee, $type, $amount, $reason, $effectiveOn, $actorUserId): LeaveBalanceEntry {
            $this->lock->forEmployee($employee->id);

            if ($amount < 0) {
                $this->assertStaysNonNegative($employee, $type, $amount, $effectiveOn);
            }

            $entry = LeaveBalanceEntry::query()->create([
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'year' => $effectiveOn->year,
                'month' => null,
                'kind' => LedgerKind::Adjustment,
                'amount' => $amount,
                'effective_on' => $effectiveOn->toDateString(),
                'reason' => $reason,
                'created_by_user_id' => $actorUserId,
            ]);

            $this->audit->record(AuditAction::BalanceAdjusted, $employee, new: [
                'kind' => LedgerKind::Adjustment->value,
                'leave_type_id' => $type->id,
                'year' => $effectiveOn->year,
                'amount' => $amount,
                'effective_on' => $effectiveOn->toDateString(),
                'reason' => $reason,
            ], meta: ['entry_id' => $entry->id], actorUserId: $actorUserId);

            return $entry->load('leaveType');
        });
    }

    private function assertStaysNonNegative(Employee $employee, LeaveType $type, float $amount, CarbonImmutable $effectiveOn): void
    {
        $dates = [$effectiveOn, CarbonImmutable::parse($effectiveOn->year.'-12-31')];

        foreach ($dates as $date) {
            $available = $this->balances->balance($employee, $type, $date, $effectiveOn->year)->available;

            if (round($available + $amount, 2) < 0) {
                throw ValidationException::withMessages(['amount' => __('leave.adjustment_negative', [
                    'available' => number_format($available, 2, '.', ''),
                ])]);
            }
        }
    }
}
