<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Calendar\Models\ScheduleOverride;

/**
 * Create (POST) or update (PATCH) a date-range override (e.g. Ramadan hours). Either
 * applies_to_everyone = true, or at least one department/employee target. Sending
 * department_ids / employee_ids replaces that list of targets.
 */
final class SaveOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        $override = $this->route('override');

        return $override instanceof ScheduleOverride
            ? Gate::allows('update', $override)
            : Gate::allows('create', ScheduleOverride::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $required = $this->route('override') instanceof ScheduleOverride ? 'sometimes' : 'required';

        return [
            'work_schedule_id' => [$required, 'uuid', Rule::exists('work_schedules', 'id')],
            'name_ar' => [$required, 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Y-m-d */
            'starts_on' => [$required, 'date_format:Y-m-d'],
            /** Y-m-d, on or after starts_on. */
            'ends_on' => [$required, 'date_format:Y-m-d'],
            'applies_to_everyone' => [$required, 'boolean'],
            /** Departments covered (each with its whole subtree). Only when applies_to_everyone = false. */
            'department_ids' => ['sometimes', 'array'],
            'department_ids.*' => ['uuid', 'distinct', Rule::exists('departments', 'id')],
            /** Employees covered. Only when applies_to_everyone = false. */
            'employee_ids' => ['sometimes', 'array'],
            'employee_ids.*' => ['uuid', 'distinct', Rule::exists('employees', 'id')->whereNull('deleted_at')],
        ];
    }

    /** @return array<string, mixed> */
    public function overrideAttributes(): array
    {
        return $this->safe()->only(['work_schedule_id', 'name_ar', 'name_en', 'starts_on', 'ends_on', 'applies_to_everyone']);
    }

    /** @return list<string>|null Null when not sent. */
    public function ids(string $key): ?array
    {
        if (! $this->has($key)) {
            return null;
        }

        return array_values(array_filter($this->array($key), is_string(...)));
    }
}
