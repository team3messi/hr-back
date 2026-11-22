<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\OwnRecordGuard;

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
        $user = $this->user();
        $employeeIds = $this->input('employee_ids');
        $departmentIds = $this->input('department_ids');

        // Security audit P-A01 / H-04: nobody puts THEMSELVES on an override (it erases their own lateness / absences),
        // by their employee id (any case) or through their own department.
        if ($user instanceof User && $user->employee_id !== null) {
            foreach (is_array($employeeIds) ? $employeeIds : [] as $id) {
                if (is_string($id) && OwnRecordGuard::same($id, $user->employee_id)) {
                    return false;
                }
            }

            $ownDepartment = $user->employee?->department_id;
            $targets = array_values(array_filter(is_array($departmentIds) ? $departmentIds : [], fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));

            // A target covers its whole subtree: a PARENT of one's own department is self-targeting too (P-A01 c).
            if ($ownDepartment !== null && $targets !== []) {
                $covered = array_map(OwnRecordGuard::canonical(...), Department::subtreeIdsOf(array_map(OwnRecordGuard::canonical(...), $targets)));

                if (in_array(OwnRecordGuard::canonical($ownDepartment), $covered, true)) {
                    return false;
                }
            }
        }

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
            'department_ids' => ['sometimes', 'array', 'max:1000'],
            'department_ids.*' => $this->elementRules('department_ids', ['uuid', 'distinct', Rule::exists('departments', 'id')]),
            /** Employees covered. Only when applies_to_everyone = false. */
            'employee_ids' => ['sometimes', 'array', 'max:1000'],
            'employee_ids.*' => $this->elementRules('employee_ids', ['uuid', 'distinct', Rule::exists('employees', 'id')->whereNull('deleted_at')]),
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

    /**
     * P-A05: an id array is capped at 1000 elements; past the cap the per-element rules (one `exists` query each,
     * a quadratic `distinct`) are not run at all: the size error on the array key is the answer.
     *
     * @param  list<mixed>  $rules
     * @return list<mixed>
     */
    private function elementRules(string $key, array $rules): array
    {
        $value = $this->input($key);

        return is_array($value) && count($value) > 1000 ? [] : $rules;
    }
}
