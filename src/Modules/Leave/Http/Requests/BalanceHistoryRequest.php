<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class BalanceHistoryRequest extends ListRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && Gate::allows(LeaveBalancePolicy::VIEW, [$employee]);
    }

    protected function filterRules(): array
    {
        return [
            'leave_type_id' => ['required', 'uuid', Rule::exists('leave_types', 'id')],
            /** Default: the current year. */
            'year' => ['sometimes', 'integer', 'between:2000,2200'],
        ];
    }

    public function year(): int
    {
        return $this->has('year') ? $this->integer('year') : CarbonImmutable::today()->year;
    }
}
