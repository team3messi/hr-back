<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\Balance;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\EntitlementResolver;

/** The employee's balance of every active type that has one (balance_mode ≠ none) and they may use, at the date. */
final readonly class ListEmployeeBalances
{
    public function __construct(
        private BalanceCalculator $balances,
        private EntitlementResolver $entitlements,
    ) {}

    /** @return list<Balance> */
    public function handle(Employee $employee, CarbonImmutable $at): array
    {
        return array_values(LeaveType::query()
            ->where('is_active', true)
            ->where('balance_mode', '!=', BalanceMode::None)
            ->orderByDesc('is_system')
            ->orderBy('name_ar')
            ->get()
            ->filter(fn (LeaveType $type): bool => $this->entitlements->isEligible($employee, $type, $at))
            ->map(fn (LeaveType $type): Balance => $this->balances->balance($employee, $type, $at))
            ->all());
    }
}
