<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;

/**
 * Create (POST) or update (PATCH) a schedule assignment. The final state must be consistent:
 * scope company → no department/employee; department → department_id only; employee → employee_id only.
 */
final class SaveAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('assignment');

        return $assignment instanceof ScheduleAssignment
            ? Gate::allows('update', $assignment)
            : Gate::allows('create', ScheduleAssignment::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $required = $this->route('assignment') instanceof ScheduleAssignment ? 'sometimes' : 'required';

        return [
            'work_schedule_id' => [$required, 'uuid', Rule::exists('work_schedules', 'id')],
            'scope' => [$required, Rule::enum(AssignmentScope::class)],
            /** Required when scope = department, otherwise null. */
            'department_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('departments', 'id')],
            /** Required when scope = employee, otherwise null. */
            'employee_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            /** Y-m-d */
            'effective_from' => [$required, 'date_format:Y-m-d'],
            /** Y-m-d, null = open-ended. */
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, mixed> */
    public function assignmentAttributes(): array
    {
        return $this->validated();
    }
}
