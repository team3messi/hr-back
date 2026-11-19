<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Models\LeaveType;

/**
 * A manual adjustment by default (append-only: create only, never update).
 *
 * @extends Factory<LeaveBalanceEntry>
 */
class LeaveBalanceEntryFactory extends Factory
{
    protected $model = LeaveBalanceEntry::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'leave_type_id' => LeaveType::factory()->accrual(),
            'year' => 2026,
            'month' => null,
            'kind' => LedgerKind::Adjustment,
            'amount' => 1,
            'effective_on' => '2026-01-01',
            'reason' => 'Factory adjustment',
            'leave_request_id' => null,
            'created_by_user_id' => null,
        ];
    }

    public function opening(float $amount, string $effectiveOn): static
    {
        return $this->state(fn (): array => [
            'kind' => LedgerKind::Opening, 'amount' => $amount, 'effective_on' => $effectiveOn,
            'year' => (int) substr($effectiveOn, 0, 4), 'month' => null, 'reason' => null,
        ]);
    }

    public function accrual(int $year, int $month, float $amount = 1.75): static
    {
        return $this->state([
            'kind' => LedgerKind::Accrual, 'amount' => $amount, 'year' => $year, 'month' => $month,
            'effective_on' => sprintf('%04d-%02d-01', $year, $month), 'reason' => null,
        ]);
    }
}
