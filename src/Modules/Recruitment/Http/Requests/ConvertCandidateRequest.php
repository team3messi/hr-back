<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Identity\Models\User;
use Modules\Identity\Rules\EmailNotTaken;
use Modules\Recruitment\Models\Candidate;
use Modules\Shared\Support\FingerprintId;

/**
 * POST candidates/{id}/convert (R6): HR (`recruitment.manage`) who may also create employees (the same right as POST
 * employees). The body = the POST employees fields the candidate does not pre-fill, with the same rules; pre-filled:
 * the Arabic full name, the hiring department, the phone, and the email and job title when not sent. No contract block here.
 */
final class ConvertCandidateRequest extends CandidateRequest
{
    protected function allowed(User $user, ?Candidate $candidate): bool
    {
        return $this->access()->manages($user) && Gate::forUser($user)->allows('create', Employee::class);
    }

    protected function prepareForValidation(): void
    {
        $id = $this->input('fingerprint_id');

        if (is_string($id)) {
            $this->merge(['fingerprint_id' => FingerprintId::normalizeNullable($id)]);
        }

        $email = $this->input('email') ?? $this->candidateEmail();

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]); // G-24: one spelling per address
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'employee_number' => ['required', 'string', 'max:32', 'not_regex:/@/', Rule::unique('employees', 'employee_number')],
            'fingerprint_id' => ['nullable', 'string', 'max:32', Rule::unique('employees', 'fingerprint_id')],
            'full_name_en' => ['nullable', 'string', 'max:255'],
            'gender' => ['required', Rule::enum(Gender::class)],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'national_id_number' => ['nullable', 'string', 'max:32', Rule::unique('employees', 'national_id_number')],
            'address' => ['nullable', 'string', 'max:2000'],
            /** The login email of the new account; default: the candidate's email (one is required, as for every new employee). */
            'email' => [$this->candidateEmail() === null ? 'required' : 'sometimes', 'email', 'max:255', new EmailNotTaken],
            /** Default: the candidate's job title. */
            'job_title_id' => ['sometimes', 'nullable', 'bail', 'uuid', Rule::exists('job_titles', 'id')],
            'hire_date' => ['required', 'date_format:Y-m-d'],
            'employment_type' => ['required', 'string', KnownEmploymentType::assignable()],
        ];
    }

    private function candidateEmail(): ?string
    {
        $email = $this->candidate()?->email;

        return $email === null || $email === '' ? null : $email;
    }

    /** @return array<string, mixed> */
    public function employeeFields(): array
    {
        return array_filter($this->validated(), fn (mixed $v): bool => $v !== null);
    }
}
