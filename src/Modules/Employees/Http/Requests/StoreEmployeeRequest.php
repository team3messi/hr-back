<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Identity\Rules\EmailNotTaken;
use Modules\Shared\Support\FingerprintId;

/**
 * Required fields per S1: employee number, Arabic full name, department, job title, hire date,
 * employment type, gender. Everything else optional.
 */
final class StoreEmployeeRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        return Gate::allows('create', Employee::class);
    }

    /** Numeric fingerprint IDs ignore leading zeros ('0007' = '7'), emails are lower-cased: before the uniqueness checks. */
    protected function prepareForValidation(): void
    {
        $id = $this->input('fingerprint_id');

        if (is_string($id)) {
            $this->merge(['fingerprint_id' => FingerprintId::normalizeNullable($id)]);
        }

        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]); // G-24: one spelling per address
        }
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Never contains "@" (G-24: a login is an email or an employee number; they must never collide). */
            'employee_number' => ['required', 'string', 'max:32', 'not_regex:/@/', Rule::unique('employees', 'employee_number')],
            /** ID of the employee on the fingerprint device. */
            'fingerprint_id' => ['nullable', 'string', 'max:32', Rule::unique('employees', 'fingerprint_id')],
            'full_name_ar' => ['required', 'string', 'max:255'],
            'full_name_en' => ['nullable', 'string', 'max:255'],
            'gender' => ['required', Rule::enum(Gender::class)],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'national_id_number' => ['nullable', 'string', 'max:32', Rule::unique('employees', 'national_id_number')],
            'phone' => ['nullable', 'string', 'max:32'],
            /** Also the login email of the employee's account (kept in sync). */
            // Owner (H-01): every new employee gets a login account, and every new account needs an email.
            'email' => ['required', 'email', 'max:255', new EmailNotTaken],
            'address' => ['nullable', 'string', 'max:2000'],
            /** Must be an active department. */
            'department_id' => ['required', 'bail', 'uuid', Rule::exists('departments', 'id')],
            /** Must be an active job title. */
            'job_title_id' => ['required', 'bail', 'uuid', Rule::exists('job_titles', 'id')],
            'hire_date' => ['required', 'date_format:Y-m-d'],
            'employment_type' => ['required', Rule::enum(EmploymentType::class)],
        ];
    }
}
