<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Enums\EmploymentType;
use Modules\Leave\Models\LeaveType;

/**
 * PUT leave-types/{id}/entitlements: eligibility and amount per employment type (I2). Only the
 * employment types sent change, and within them only the fields sent.
 */
final class SaveEntitlementDefaultsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $type = $this->route('leaveType');

        return $type instanceof LeaveType && Gate::allows('update', $type);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $rules = [
            /** Object keyed by employment type (permanent, fixed_term, part_time, trainee). */
            'entitlements' => ['required', 'array:'.implode(',', array_column(EmploymentType::cases(), 'value')), 'min:1'],
        ];

        foreach (EmploymentType::cases() as $employmentType) {
            $key = "entitlements.{$employmentType->value}";
            $rules[$key] = ['sometimes', 'array:is_eligible,amount', 'min:1'];
            /** Whether employees of this type may use the leave type. */
            $rules["{$key}.is_eligible"] = ['sometimes', 'boolean'];
            /** Days per year, or minutes per month for hourly leave; null for types without a balance. */
            $rules["{$key}.amount"] = ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999', 'decimal:0,2'];
        }

        return $rules;
    }

    /** @return array<string, array{is_eligible?: bool, amount?: float|null}> employment type => changes */
    public function changes(): array
    {
        $changes = [];

        foreach (EmploymentType::cases() as $employmentType) {
            $key = "entitlements.{$employmentType->value}";

            if (! $this->has($key)) {
                continue;
            }

            $change = [];

            if ($this->has("{$key}.is_eligible")) {
                $change['is_eligible'] = $this->boolean("{$key}.is_eligible");
            }

            if ($this->exists("{$key}.amount")) {
                $change['amount'] = $this->filled("{$key}.amount") ? $this->float("{$key}.amount") : null;
            }

            $changes[$employmentType->value] = $change;
        }

        return $changes;
    }
}
