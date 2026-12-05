<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Attendance\Policies\AttendanceViewPolicy;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Organization\Models\Department;

/**
 * Monthly totals: of the route's employee, or of `department_id` (department endpoint). Authorized (T6) first;
 * an unknown or malformed department id answers 403.
 */
final class MonthlyAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        if ($employee instanceof Employee) {
            return Gate::allows(AttendanceViewPolicy::VIEW_EMPLOYEE, [$employee]);
        }

        $department = $this->department();

        return $department instanceof Department && Gate::allows(AttendanceViewPolicy::VIEW_DEPARTMENT, [$department]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'department_id' => [$this->route('employee') instanceof Employee ? 'prohibited' : 'required', 'uuid'],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            /** permanent | fixed_term | part_time | trainee: narrows the list (never widens the scope). */
            'employment_type' => ['sometimes', 'string', new KnownEmploymentType],
        ];
    }

    public function department(): ?Department
    {
        $id = $this->query('department_id');

        return is_string($id) && Str::isUuid($id) ? Department::query()->find($id) : null;
    }

    public function year(): int
    {
        return $this->integer('year');
    }

    public function month(): int
    {
        return $this->integer('month');
    }

    public function employmentType(): ?EmploymentType
    {
        return $this->has('employment_type') ? EmploymentType::tryFrom($this->string('employment_type')->toString()) : null;
    }
}
