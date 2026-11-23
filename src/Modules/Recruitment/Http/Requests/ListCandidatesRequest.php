<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Models\Candidate;

/** GET candidates: HR (all) and department heads (their exact departments, R1); the filters only narrow that scope. */
final class ListCandidatesRequest extends CandidateRequest
{
    protected function allowed(User $user, ?Candidate $candidate): bool
    {
        return $this->access()->mayList($user);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Search in the name (HR: also phone and email). */
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** new | interview | accepted | rejected */
            'stage' => ['sometimes', 'nullable', Rule::enum(CandidateStage::class)],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function search(): ?string
    {
        return $this->filled('q') ? $this->string('q')->trim()->toString() : null;
    }

    public function stage(): ?CandidateStage
    {
        return $this->filled('stage') ? CandidateStage::from($this->string('stage')->toString()) : null;
    }

    public function departmentId(): ?string
    {
        return $this->filled('department_id') ? $this->string('department_id')->lower()->toString() : null;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
