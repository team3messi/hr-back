<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class BalancesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && Gate::allows(LeaveBalancePolicy::VIEW, [$employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Y-m-d; default today. Future dates include the accrual projected up to then. */
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    public function atDate(): CarbonImmutable
    {
        return $this->has('date') ? CarbonImmutable::parse($this->string('date')->toString()) : CarbonImmutable::today();
    }
}
