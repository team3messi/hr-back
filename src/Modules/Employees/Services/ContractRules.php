<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;

/**
 * Contract rules shared by create and update:
 * - S3: end date required for fixed_term and trainee; ends_on >= starts_on;
 * - P6: no overlapping contracts for the same employee (open-ended contracts run forever).
 */
final class ContractRules
{
    public function assert(string $employeeId, EmploymentType $type, Carbon $startsOn, ?Carbon $endsOn, ?string $ignoreContractId = null): void
    {
        if ($endsOn === null && $type->requiresEndDate()) {
            throw ValidationException::withMessages(['ends_on' => __('employees.contract_end_required')]);
        }

        if ($endsOn !== null && $endsOn->lt($startsOn)) {
            throw ValidationException::withMessages(['ends_on' => __('employees.contract_end_before_start')]);
        }

        $overlapping = Contract::query()
            ->where('employee_id', $employeeId)
            ->when($ignoreContractId, fn (Builder $q, string $id) => $q->whereKeyNot($id))
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn->toDateString()))
            ->when($endsOn, fn (Builder $q, Carbon $end) => $q->where('starts_on', '<=', $end->toDateString()))
            ->orderBy('starts_on')
            ->first();

        if ($overlapping !== null) {
            throw ValidationException::withMessages(['starts_on' => __('employees.contract_overlap', [
                'start' => $overlapping->starts_on->toDateString(),
                'end' => $overlapping->ends_on?->toDateString() ?? '…',
            ])]);
        }
    }
}
