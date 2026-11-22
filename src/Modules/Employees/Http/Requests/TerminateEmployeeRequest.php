<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\CaseSalary;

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

    /**
     * M-6: a termination case's free text never carries the employee's salary figure.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $text = $this->input('termination_reason');
            $employeeId = $this->route('employee') instanceof Employee ? $this->route('employee')->id : null;

            if (is_string($text) && $employeeId !== null && app(CaseSalary::class)->mentions($text, [app(CaseSalary::class)->current($employeeId)])) {
                $validator->errors()->add('termination_reason', __('employees.salary_in_note'));
            }
        }];
    }
}
