<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Organization\Models\Department;

final class UpdateDepartmentRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        return $this->route('department') instanceof Department && Gate::allows('update', $this->route('department'));
    }

    /**
     * Ids are compared as strings later (self checks, cycle check): accept an upper-case uuid but store and compare
     * it in Postgres' canonical lower case (G-07 re-verification).
     */
    protected function prepareForValidation(): void
    {
        foreach (['parent_id', 'manager_employee_id'] as $key) {
            $value = $this->input($key);

            if (is_string($value)) {
                $this->merge([$key => Str::lower($value)]);
            }
        }
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $department = $this->route('department');
        $ignoreId = $department instanceof Department ? $department->id : null;

        return [
            'code' => ['sometimes', 'required', 'string', 'max:32', Rule::unique('departments', 'code')->ignore($ignoreId)],
            'name_ar' => ['sometimes', 'required', 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** New parent; must be active and not this department or one of its descendants. Null = top-level. */
            'parent_id' => ['sometimes', 'nullable', 'bail', 'uuid', Rule::exists('departments', 'id')],
            /** New manager (active employee), or null to remove the manager. */
            'manager_employee_id' => ['sometimes', 'nullable', 'bail', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
        ];
    }
}
