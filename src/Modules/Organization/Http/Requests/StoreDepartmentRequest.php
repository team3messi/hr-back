<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Organization\Models\Department;

final class StoreDepartmentRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        return Gate::allows('create', Department::class);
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
        return [
            'code' => ['required', 'string', 'max:32', Rule::unique('departments', 'code')],
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            /** Parent department; must be active. Null = top-level department. */
            'parent_id' => ['nullable', 'bail', 'uuid', Rule::exists('departments', 'id')],
            /** Manager; must be an active employee. One person may manage several departments. */
            'manager_employee_id' => ['nullable', 'bail', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
        ];
    }
}
