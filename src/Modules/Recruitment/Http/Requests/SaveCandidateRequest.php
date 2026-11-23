<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateSource;
use Modules\Recruitment\Models\Candidate;

/**
 * POST candidates / PATCH candidates/{id}: HR only (R2: the hiring head never edits, nor moves a candidate into its
 * reach). R5: name, phone, email, hiring department, job title, source; never a national id or a birth date.
 */
final class SaveCandidateRequest extends CandidateRequest
{
    protected function allowed(User $user, ?Candidate $candidate): bool
    {
        return $this->access()->manages($user);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->candidate() === null ? 'required' : 'sometimes';

        return [
            'full_name' => [$required, 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            /** The hiring department (its head sees the candidate, R1). */
            'department_id' => [$required, 'uuid', Rule::exists('departments', 'id')],
            'job_title_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('job_titles', 'id')],
            /** referral | advert | other */
            'source' => [$required, Rule::enum(CandidateSource::class)],
        ];
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        return $this->safe()->only(['full_name', 'phone', 'email', 'department_id', 'job_title_id', 'source']);
    }
}
