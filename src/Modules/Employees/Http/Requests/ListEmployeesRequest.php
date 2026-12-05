<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Identity\Enums\Permission;

final class ListEmployeesRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        // F6 (M-7): ordering or filtering by salary reveals the values, so only salary viewers (HR) may use them.
        $salaryViewer = $this->user()?->can(Permission::EmployeesViewFinancial->value) ?? false;
        $salaryRule = fn (array $rules): array => $salaryViewer ? ['sometimes', ...$rules] : ['prohibited'];

        return [
            /** Only employees of this department (exact department, not its sub-departments). */
            'department_id' => ['sometimes', 'uuid'],
            /** No default: active and terminated employees are both returned unless filtered. */
            'status' => ['sometimes', Rule::enum(EmployeeStatus::class)],
            'employment_type' => ['sometimes', 'string', new KnownEmploymentType],
            /** Part of the Arabic or English name, or of the employee number (case-insensitive). */
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** `salary` / `-salary` (active contract's salary; employees without one last). HR only (F6): 422 otherwise. Default: employee number. */
            'sort' => $salaryRule([Rule::in(['salary', '-salary'])]),
            /** Active contract's salary at least this (IQD). HR only (F6): 422 otherwise. */
            'salary_min' => $salaryRule(['numeric', 'min:0']),
            /** Active contract's salary at most this (IQD). HR only (F6): 422 otherwise. */
            'salary_max' => $salaryRule(['numeric', 'min:0']),
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /** @return array{department_id: ?string, status: ?EmployeeStatus, employment_type: ?EmploymentType, search: ?string, sort: ?string, salary_min: ?string, salary_max: ?string} */
    public function filters(): array
    {
        return [
            'sort' => $this->filled('sort') ? $this->string('sort')->toString() : null,
            'salary_min' => $this->filled('salary_min') ? $this->string('salary_min')->toString() : null,
            'salary_max' => $this->filled('salary_max') ? $this->string('salary_max')->toString() : null,
            'department_id' => $this->filled('department_id') ? $this->string('department_id')->toString() : null,
            'status' => $this->enum('status', EmployeeStatus::class),
            'employment_type' => EmploymentType::tryFrom($this->string('employment_type')->toString()),
            'search' => $this->filled('search') ? $this->string('search')->trim()->toString() : null,
        ];
    }
}
