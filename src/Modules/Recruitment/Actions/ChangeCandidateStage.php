<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Enums\RejectionReason;
use Modules\Recruitment\Events\InterviewScheduled;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Models\CandidateStageEvent;
use Modules\Recruitment\Services\CandidateAudit;
use Modules\Shared\Enums\AuditAction;

/**
 * HR moves a candidate (R2; transitions: CandidateStage::canMoveTo). An interview (or a rescheduled one) needs its
 * date and time and tells the hiring head (R9). A rejection needs a reason category (R8) and starts the 6-month purge
 * clock (R7). A converted or purged candidate never moves (422).
 */
final readonly class ChangeCandidateStage
{
    public const int PURGE_MONTHS = 6;

    public function __construct(private CandidateAudit $audit) {}

    public function handle(Candidate $candidate, User $actor, CandidateStage $to, ?string $interviewAt, ?RejectionReason $reason, ?string $note): Candidate
    {
        return DB::transaction(function () use ($candidate, $actor, $to, $interviewAt, $reason, $note): Candidate {
            $locked = Candidate::query()->lockForUpdate()->findOrFail($candidate->id);
            $from = $locked->stage;

            if ($locked->isReadOnly()) {
                throw ValidationException::withMessages(['candidate' => __('recruitment.read_only')]);
            }

            if (! $from->canMoveTo($to)) {
                throw ValidationException::withMessages(['stage' => __('recruitment.stage_not_allowed', ['from' => $from->value, 'to' => $to->value])]);
            }

            $now = now();
            $original = $locked->getAttributes();
            $locked->fill([
                'stage' => $to,
                'stage_changed_at' => $now,
                'interview_at' => $to === CandidateStage::Interview && $interviewAt !== null ? CarbonImmutable::parse($interviewAt) : $locked->interview_at,
                'rejection_reason' => $to === CandidateStage::Rejected ? $reason : null,
                'rejection_note' => $to === CandidateStage::Rejected ? $note : null,
                'purge_after' => $to === CandidateStage::Rejected ? $now->copy()->addMonthsNoOverflow(self::PURGE_MONTHS) : null,
            ])->save();
            CandidateStageEvent::query()->create([
                'candidate_id' => $locked->id, 'from_stage' => $from, 'to_stage' => $to, 'actor_user_id' => $actor->id, 'occurred_at' => $now,
            ]);
            $this->audit->updated($locked, $original, $actor->id, AuditAction::CandidateStageChanged);

            if ($to === CandidateStage::Interview) {
                DB::afterCommit(fn () => InterviewScheduled::dispatch($locked->id));
            }

            return $locked;
        });
    }
}
