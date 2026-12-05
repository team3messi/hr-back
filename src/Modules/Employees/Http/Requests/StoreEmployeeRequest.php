<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Identity\Rules\EmailNotTaken;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Shared\Support\FingerprintId;

/**
 * Required fields per S1: employee number, Arabic full name, department, job title, hire date,
 * employment type, gender. Everything else optional.
 *
 * W-10: an optional `contract` block creates the first contract in the same transaction, with exactly the rules and
 * rights of POST employees/{id}/contracts (StoreContractRequest's rules under `contract.*`; `contracts.manage`
 * through OwnRecordGuard, checked again on the saved employee).
 */
final class StoreEmployeeRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        if (! Gate::allows('create', Employee::class)) {
            return false;
        }

        $user = $this->user();

        // The new employee has no id yet: a fresh one is never the actor's own record (CreateEmployee re-checks the real one).
        return ! $this->has('contract') || ($user instanceof User && OwnRecordGuard::mayActOn($user, Str::uuid7()->toString(), Permission::ContractsManage));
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

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['fingerprint_id.unique' => __('attendance_import.fingerprint_taken')];
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Leave it out: the system numbers every new employee `emp-0001`, `emp-0002`, … Never contains "@" (G-24: a login is an email or an employee number; they must never collide). */
            'employee_number' => ['nullable', 'string', 'max:32', 'not_regex:/@/', Rule::unique('employees', 'employee_number')],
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
            'employment_type' => ['required', 'string', KnownEmploymentType::assignable()],
            /** W-10: optional first contract, same fields and rules as POST employees/{id}/contracts. */
            'contract' => ['sometimes', 'array:type,starts_on,ends_on,notes,salary,file', 'required_array_keys:type,starts_on'],
            ...self::contractRules(),
        ];
    }

    /**
     * StoreContractRequest's rules under `contract.`, with field references (e.g. `after_or_equal:starts_on`) prefixed.
     *
     * @return array<string, mixed>
     */
    private static function contractRules(): array
    {
        $rules = (new StoreContractRequest)->rules();
        $fields = array_keys($rules);
        $prefixed = [];

        foreach ($rules as $field => $fieldRules) {
            $prefixed["contract.{$field}"] = array_map(function (mixed $rule) use ($fields): mixed {
                if (! is_string($rule) || ! str_contains($rule, ':')) {
                    return $rule;
                }

                [$name, $parameters] = explode(':', $rule, 2);
                $parameters = array_map(fn (string $p): string => in_array($p, $fields, true) ? "contract.{$p}" : $p, explode(',', $parameters));

                return $name.':'.implode(',', $parameters);
            }, match (true) {
                is_array($fieldRules) => $fieldRules,
                is_string($fieldRules) => explode('|', $fieldRules),
                default => [$fieldRules],
            });
        }

        // Inside the block, the type and start are required only when the block is sent.
        foreach (['contract.type', 'contract.starts_on'] as $field) {
            $prefixed[$field] = ['required_with:contract', ...array_filter($prefixed[$field], fn (mixed $rule): bool => $rule !== 'required')];
        }

        return $prefixed;
    }
}
