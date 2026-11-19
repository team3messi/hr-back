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
use Modules\Leave\Services\LeaveLock;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Records an employee's opening balance for a type and year (D9): the balance at go-live. Entered once
 * per type and year (later corrections are adjustments). Only accrual_monthly and annual_grant types.
 * Credits and request days dated on or before it are folded into it; accrual continues after its month.
 */
final readonly class RecordOpeningBalance
{
    public function __construct(
        private LeaveLock $lock,
        private AuditLogger $audit,
    ) {}

    public function handle(Employee $employee, LeaveType $type, float $amount, CarbonImmutable $effectiveOn, ?string $actorUserId): LeaveBalanceEntry
    {
        if (! in_array($type->balance_mode, [BalanceMode::AccrualMonthly, BalanceMode::AnnualGrant], true)) {
            throw ValidationException::withMessages(['leave_type_id' => __('leave.opening_not_allowed')]);
        }

        if ($effectiveOn->lt($employee->hire_date)) {
            throw ValidationException::withMessages(['effective_on' => __('leave.before_hire_date', ['date' => $employee->hire_date->toDateString()])]);
        }

        return DB::transaction(function () use ($employee, $type, $amount, $effectiveOn, $actorUserId): LeaveBalanceEntry {
            $this->lock->forEmployee($employee->id);

            $exists = LeaveBalanceEntry::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $type->id)
                ->where('year', $effectiveOn->year)
                ->where('kind', LedgerKind::Opening)
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages(['leave_type_id' => __('leave.opening_exists', ['year' => $effectiveOn->year])]);
            }

            $entry = LeaveBalanceEntry::query()->create([
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'year' => $effectiveOn->year,
                'month' => null,
                'kind' => LedgerKind::Opening,
                'amount' => $amount,
                'effective_on' => $effectiveOn->toDateString(),
                'reason' => null,
                'created_by_user_id' => $actorUserId,
            ]);

            $this->audit->record(AuditAction::BalanceAdjusted, $employee, new: [
                'kind' => LedgerKind::Opening->value,
                'leave_type_id' => $type->id,
                'year' => $effectiveOn->year,
                'amount' => $amount,
                'effective_on' => $effectiveOn->toDateString(),
            ], meta: ['entry_id' => $entry->id], actorUserId: $actorUserId);

            return $entry->load('leaveType');
        });
    }
}
