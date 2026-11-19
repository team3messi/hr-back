<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class OpeningBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && Gate::allows(LeaveBalancePolicy::MANAGE, [$employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'leave_type_id' => ['required', 'uuid', Rule::exists('leave_types', 'id')],
            /** Balance at go-live (days, 2 decimals). */
            'amount' => ['required', 'numeric', 'min:0', 'max:9999', 'decimal:0,2'],
            /** Y-m-d go-live date, default today, not in the future. */
            'effective_on' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    public function effectiveOn(): CarbonImmutable
    {
        return $this->has('effective_on') ? CarbonImmutable::parse($this->string('effective_on')->toString()) : CarbonImmutable::today();
    }
}
