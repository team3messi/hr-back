<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class StoreEntitlementOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && Gate::allows(LeaveBalancePolicy::MANAGE, [$employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $employee = $this->route('employee');

        return [
            'leave_type_id' => ['required', 'uuid', Rule::exists('leave_types', 'id')],
            /** Days per year, or minutes per month for hourly leave. Final: never pro-rated. */
            'amount' => ['required', 'numeric', 'min:0', 'max:99999', 'decimal:0,2'],
            /** Y-m-d. In effect from this date until the next override of the same type. */
            'effective_from' => [
                'required', 'date_format:Y-m-d',
                Rule::unique('employee_leave_entitlements', 'effective_from')
                    ->where('employee_id', $employee instanceof Employee ? $employee->id : null)
                    ->where('leave_type_id', $this->input('leave_type_id')),
            ],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function optionalReason(): ?string
    {
        return $this->filled('reason') ? $this->string('reason')->toString() : null;
    }
}
