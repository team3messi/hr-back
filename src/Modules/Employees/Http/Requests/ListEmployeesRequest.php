<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;

final class ListEmployeesRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Only employees of this department (exact department, not its sub-departments). */
            'department_id' => ['sometimes', 'uuid'],
            /** No default: active and terminated employees are both returned unless filtered. */
            'status' => ['sometimes', Rule::enum(EmployeeStatus::class)],
            'employment_type' => ['sometimes', Rule::enum(EmploymentType::class)],
            /** Part of the Arabic or English name, or of the employee number (case-insensitive). */
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /** @return array{department_id: ?string, status: ?EmployeeStatus, employment_type: ?EmploymentType, search: ?string} */
    public function filters(): array
    {
        return [
            'department_id' => $this->filled('department_id') ? $this->string('department_id')->toString() : null,
            'status' => $this->enum('status', EmployeeStatus::class),
            'employment_type' => $this->enum('employment_type', EmploymentType::class),
            'search' => $this->filled('search') ? $this->string('search')->trim()->toString() : null,
        ];
    }
}
