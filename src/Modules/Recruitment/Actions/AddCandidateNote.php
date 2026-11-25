<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateNoteKind;
use Modules\Recruitment\Events\InterviewNotesAdded;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Models\CandidateNote;
use Modules\Recruitment\Services\CandidateAudit;

/** Adds a note (R3; who may add which kind is the request's). Interview notes tell HR (R9). Not on a converted or purged (read-only) candidate. */
final readonly class AddCandidateNote
{
    public function __construct(private CandidateAudit $audit) {}

    public function handle(Candidate $candidate, User $author, CandidateNoteKind $kind, string $body): CandidateNote
    {
        return DB::transaction(function () use ($candidate, $author, $kind, $body): CandidateNote {
            $locked = Candidate::query()->lockForUpdate()->findOrFail($candidate->id);

            if ($locked->isReadOnly()) {
                throw ValidationException::withMessages(['candidate' => __('recruitment.read_only')]);
            }

            $note = CandidateNote::query()->create(['candidate_id' => $locked->id, 'author_user_id' => $author->id, 'kind' => $kind, 'body' => $body]);
            $this->audit->noteAdded($locked, $note, $author->id);

            if ($kind === CandidateNoteKind::Interview) {
                DB::afterCommit(fn () => InterviewNotesAdded::dispatch($locked->id, $author->id));
            }

            return $note->load('author.employee');
        });
    }
}
