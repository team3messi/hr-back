<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmploymentType;
use Modules\Leave\Models\LeaveEntitlementDefault;
use Modules\Leave\Models\LeaveType;

/**
 * Sets eligibility and the default amount of a type per employment type (R4, D8, I2). Types without a
 * balance (unpaid, maternity) take no amount. Minute amounts (hourly leave) must be multiples of the
 * type's step. A missing row means eligible with no amount.
 */
final class SaveEntitlementDefaults
{
    /**
     * @param  array<string, array{is_eligible?: bool, amount?: float|null}>  $changes
     * @return Collection<int, array{employment_type: EmploymentType, is_eligible: bool, amount: float|null}>
     */
    public function handle(LeaveType $type, array $changes): Collection
    {
        $errors = [];

        foreach ($changes as $employmentType => $change) {
            $amount = $change['amount'] ?? null;

            if ($amount === null) {
                continue;
            }

            if (! $type->hasBalance()) {
                $errors["entitlements.{$employmentType}.amount"] = __('leave.no_balance_type');
            } elseif ($type->isHourly() && fmod($amount, max(1, $type->step_minutes ?? 1)) !== 0.0) {
                $errors["entitlements.{$employmentType}.amount"] = __('leave.minutes_step', ['step' => $type->step_minutes]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($type, $changes): void {
            foreach ($changes as $employmentType => $change) {
                $default = LeaveEntitlementDefault::query()->firstOrNew(
                    ['leave_type_id' => $type->id, 'employment_type' => $employmentType],
                    ['is_eligible' => true, 'amount' => null],
                );
                $default->fill($change)->save();
            }
        });

        return $this->list($type);
    }

    /** @return Collection<int, array{employment_type: EmploymentType, is_eligible: bool, amount: float|null}> */
    public function list(LeaveType $type): Collection
    {
        $defaults = LeaveEntitlementDefault::query()->where('leave_type_id', $type->id)->get()
            ->keyBy(fn (LeaveEntitlementDefault $d): string => $d->employment_type->value);

        return collect(EmploymentType::cases())->map(function (EmploymentType $employmentType) use ($defaults): array {
            $default = $defaults->get($employmentType->value);

            return [
                'employment_type' => $employmentType,
                'is_eligible' => $default === null || $default->is_eligible,
                'amount' => $default?->amount,
            ];
        });
    }
}
