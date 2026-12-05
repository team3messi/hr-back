<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\PeriodType;
use Modules\Performance\Services\EvaluationAccess;

final class AddEvaluationRequest extends FormRequest
{
    /** V41: HR (performance.manage) or one of the employee's managers; never oneself. */
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        return $user instanceof User && $employee instanceof Employee
            && app(EvaluationAccess::class)->canAdd($user, $employee);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** V55: monthly (default) | weekly | custom */
            'period_type' => ['sometimes', Rule::enum(PeriodType::class)],
            /** Monthly forms. */
            'year' => [Rule::requiredIf(fn (): bool => $this->periodType() === PeriodType::Monthly), 'integer', 'between:2000,2100'],
            'month' => [Rule::requiredIf(fn (): bool => $this->periodType() === PeriodType::Monthly), 'integer', 'between:1,12'],
            /** Weekly: the first of the seven days. Custom: the first chosen day. Y-m-d. */
            'starts_on' => [Rule::requiredIf(fn (): bool => $this->periodType() !== PeriodType::Monthly), 'date_format:Y-m-d', 'after:1999-12-31'],
            /** Custom: the last chosen day. Y-m-d. */
            'ends_on' => [Rule::requiredIf(fn (): bool => $this->periodType() === PeriodType::Custom), 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];
    }

    public function periodType(): PeriodType
    {
        $value = $this->input('period_type');

        return (is_string($value) ? PeriodType::tryFrom($value) : null) ?? PeriodType::Monthly;
    }
}
