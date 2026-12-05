<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Identity\Rules\EmailNotTaken;
use Modules\Identity\Services\AccountAuthority;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Shared\Support\FingerprintId;

final class UpdateEmployeeRequest extends FormRequest
{
    /**
     * Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors.
     * G-41 / decision (e): the e-mail of an employee whose account is sensitive never changes through the API (403).
     */
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        $actor = $this->user();

        // H-04 / G-10: never one's own employee record (another HR member, or the CEO / Deputy when none exists).
        if (! $employee instanceof Employee || ! $actor instanceof User || ! OwnRecordGuard::mayActOn($actor, $employee, Permission::EmployeesManage)) {
            return false;
        }

        $account = $employee->user;

        if ($account instanceof User && $this->has('email') && $this->input('email') !== $employee->email
            && AccountAuthority::sensitiveRequirement($account) !== null) {
            // G-41 / decision (e): a sensitive account's email changes on the server only, whoever asks. Still a 403,
            // with the reason, so HR knows to put the email back instead of seeing the generic refusal.
            throw new AuthorizationException(__('identity.sensitive_email_server_only'));
        }

        return true;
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
        $employee = $this->route('employee');
        $employeeId = $employee instanceof Employee ? $employee->id : null;
        $userId = $employee instanceof Employee ? $employee->user?->id : null;
        // HR may prepare a record before day one; once the employee has started, the hire date is in the past.
        $notStartedYet = $employee instanceof Employee && $employee->hire_date->gt(Carbon::today());

        return [
            /** Never contains "@" (G-24: a login is an email or an employee number; they must never collide). */
            'employee_number' => ['sometimes', 'required', 'string', 'max:32', 'not_regex:/@/', Rule::unique('employees', 'employee_number')->ignore($employeeId)],
            'fingerprint_id' => ['sometimes', 'nullable', 'string', 'max:32', Rule::unique('employees', 'fingerprint_id')->ignore($employeeId)],
            'full_name_ar' => ['sometimes', 'required', 'string', 'max:255'],
            'full_name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'gender' => ['sometimes', 'required', Rule::enum(Gender::class)],
            'date_of_birth' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before:today'],
            'national_id_number' => ['sometimes', 'nullable', 'string', 'max:32', Rule::unique('employees', 'national_id_number')->ignore($employeeId)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            /** Changing it also changes the login email of the linked account (S2). */
            'email' => [
                'sometimes', 'nullable', 'email', 'max:255',
                new EmailNotTaken(is_string($userId) ? $userId : null, is_string($employeeId) ? $employeeId : null),
            ],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            /** Must be an active department. A change closes the current job-history period and opens a new one. */
            'department_id' => ['sometimes', 'required', 'bail', 'uuid', Rule::exists('departments', 'id')],
            /** R8 (HR only): the employee's room (an active room), or null for none. */
            'room_id' => ['sometimes', 'nullable', 'bail', 'uuid', Rule::exists('rooms', 'id')->where('is_active', true)],
            /** Must be an active job title. A change closes the current job-history period and opens a new one. */
            'job_title_id' => ['sometimes', 'required', 'bail', 'uuid', Rule::exists('job_titles', 'id')],
            /**
             * Correction of the hire date. May be in the future only while the employee has not started yet
             * (current hire date after today); otherwise not after today. The first job-history period's start
             * moves with it; rejected if it would fall after that period's end. For a terminated employee it
             * cannot be after `terminated_at`.
             */
            'hire_date' => [
                'sometimes', 'required', 'date_format:Y-m-d',
                ...($notStartedYet ? [] : ['before_or_equal:today']),
            ],
            'employment_type' => ['sometimes', 'required', 'string', KnownEmploymentType::assignable($this->currentEmploymentType())],
            /**
             * Correction for an already-terminated employee only (422 otherwise; use the terminate endpoint):
             * not in the future, not before the hire date nor the start of the last job-history period, whose
             * end date follows it. There is no re-activation.
             */
            'terminated_at' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:today'],
            /** Correction for an already-terminated employee only. */
            'termination_reason' => ['sometimes', 'required', 'string', 'max:2000'],
            /**
             * Start date of the new department / job title / employment type (default today). Not in the future, not before the
             * current period started nor before the hire date. Ignored when none of them changes. Several
             * changes in one request open ONE new period.
             * Before the employee has started (current hire date after today) a change is a correction of the
             * first period: omit this, or send the (resulting) hire date.
             */
            'effective_date' => [
                'sometimes', 'nullable', 'date_format:Y-m-d',
                ...($notStartedYet ? [] : ['before_or_equal:today']),
            ],
        ];
    }

    /** The employee's own type may be sent back even when it was cancelled since. */
    private function currentEmploymentType(): ?string
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee ? $employee->employment_type->value : null;
    }
}
