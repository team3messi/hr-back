<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;

final class TerminateEmployeeRequest extends FormRequest
{
    /**
     * Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors.
     * Nobody terminates their own employee record: it would close their own account for good (owner rule).
     */
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee
            && $this->user()?->employee_id !== $employee->id
            && Gate::allows('update', $employee);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Last day of employment: not in the future and not before the hire date. */
            'terminated_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'termination_reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
