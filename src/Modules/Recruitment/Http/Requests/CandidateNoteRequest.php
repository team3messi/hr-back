<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateNoteKind;
use Modules\Recruitment\Models\Candidate;

/** POST candidates/{id}/notes (R3): interview notes by HR or the hiring head; general notes by HR only. */
final class CandidateNoteRequest extends CandidateRequest
{
    protected function allowed(User $user, ?Candidate $candidate): bool
    {
        return $this->access()->manages($user)
            || ($candidate !== null && $this->input('kind') === CandidateNoteKind::Interview->value && $this->access()->heads($user, $candidate));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** interview (HR and the hiring head) | general (HR only) */
            'kind' => ['required', Rule::enum(CandidateNoteKind::class)],
            'body' => ['required', 'string', 'max:5000'],
        ];
    }

    public function kind(): CandidateNoteKind
    {
        return CandidateNoteKind::from($this->string('kind')->toString());
    }
}
