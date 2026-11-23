<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Enums\RejectionReason;
use Modules\Recruitment\Models\Candidate;

/** POST candidates/{id}/stage: HR only (R2, the interview included). R8: a rejection needs a reason category. */
final class ChangeCandidateStageRequest extends CandidateRequest
{
    protected function allowed(User $user, ?Candidate $candidate): bool
    {
        return $this->access()->manages($user);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** new | interview | accepted | rejected */
            'stage' => ['required', Rule::enum(CandidateStage::class)],
            /** The interview's date and time (stage interview; not in the past). */
            'interview_at' => ['required_if:stage,interview', 'prohibited_unless:stage,interview', 'nullable', 'date', 'after_or_equal:now'],
            /** qualifications | experience | salary_expectation | position_filled | withdrew | other (stage rejected). */
            'rejection_reason' => ['required_if:stage,rejected', 'prohibited_unless:stage,rejected', 'nullable', Rule::enum(RejectionReason::class)],
            /** Optional free text (deleted by the purge, R7). */
            'rejection_note' => ['prohibited_unless:stage,rejected', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function stage(): CandidateStage
    {
        return CandidateStage::from($this->string('stage')->toString());
    }

    public function interviewAt(): ?string
    {
        return $this->filled('interview_at') ? $this->string('interview_at')->toString() : null;
    }

    public function rejectionReason(): ?RejectionReason
    {
        return $this->filled('rejection_reason') ? RejectionReason::from($this->string('rejection_reason')->toString()) : null;
    }

    public function rejectionNote(): ?string
    {
        return $this->filled('rejection_note') ? $this->string('rejection_note')->toString() : null;
    }
}
