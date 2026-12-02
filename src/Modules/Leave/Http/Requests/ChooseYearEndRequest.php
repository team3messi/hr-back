<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\YearEndChoice;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class ChooseYearEndRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && Gate::allows(LeaveBalancePolicy::CHOOSE_YEAR_END, [$employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** `carry_over` (the remaining days move to next year) or `payout` (paid instead; HR approves). */
            'choice' => ['required', Rule::enum(YearEndChoice::class)],
        ];
    }

    public function choice(): YearEndChoice
    {
        return $this->enum('choice', YearEndChoice::class) ?? YearEndChoice::Payout;
    }
}
