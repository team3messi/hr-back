<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Events\CandidateForDepartment;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Models\CandidateStageEvent;
use Modules\Recruitment\Services\CandidateAudit;

/**
 * HR creates or edits a candidate (R2, R5). A converted or purged candidate is read-only (422). A new candidate, or one
 * moved to another hiring department, is announced to that department's head (R9, after the commit).
 */
final readonly class SaveCandidate
{
    public function __construct(private CandidateAudit $audit) {}

    /** @param  array<string, mixed>  $values */
    public function handle(?Candidate $candidate, array $values, User $actor): Candidate
    {
        return DB::transaction(function () use ($candidate, $values, $actor): Candidate {
            if ($candidate === null) {
                $now = now();
                $created = Candidate::query()->create([
                    ...$values,
                    'stage' => CandidateStage::New,
                    'stage_changed_at' => $now,
                    'created_by_user_id' => $actor->id,
                ]);
                CandidateStageEvent::query()->create([
                    'candidate_id' => $created->id, 'from_stage' => null, 'to_stage' => CandidateStage::New,
                    'actor_user_id' => $actor->id, 'occurred_at' => $now,
                ]);
                $this->audit->created($created, $actor->id);
                DB::afterCommit(fn () => CandidateForDepartment::dispatch($created->id));

                return $created;
            }

            $locked = Candidate::query()->lockForUpdate()->findOrFail($candidate->id);

            if ($locked->isReadOnly()) {
                throw ValidationException::withMessages(['candidate' => __('recruitment.read_only')]);
            }

            $original = $locked->getAttributes();
            $locked->fill($values)->save();
            $this->audit->updated($locked, $original, $actor->id);

            if ($locked->wasChanged('department_id')) {
                DB::afterCommit(fn () => CandidateForDepartment::dispatch($locked->id));
            }

            return $locked;
        });
    }
}
