<?php

declare(strict_types=1);

namespace Modules\Recruitment\Listeners;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Recruitment\Events\CandidateForDepartment;
use Modules\Recruitment\Events\InterviewNotesAdded;
use Modules\Recruitment\Events\InterviewScheduled;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAccess;

/**
 * R9: the exact hiring head is told "new candidate for your department" and "interview scheduled"; HR
 * (`recruitment.manage`, never the author) "interview notes added". In-app: the candidate's name at most (never contacts,
 * the CV or note text); pushes are generic (QueueWebPush: `recruitment_`).
 */
final readonly class SendRecruitmentNotifications
{
    public function __construct(private Notifier $notifier, private CandidateAccess $access) {}

    public function newCandidate(CandidateForDepartment $event): void
    {
        $this->toHead($event->candidateId, 'recruitment_candidate_new');
    }

    public function interviewScheduled(InterviewScheduled $event): void
    {
        $this->toHead($event->candidateId, 'recruitment_interview_scheduled');
    }

    public function notesAdded(InterviewNotesAdded $event): void
    {
        $candidate = Candidate::query()->with('department')->find($event->candidateId);

        if (! $candidate instanceof Candidate) {
            return;
        }

        $hr = User::permission(Permission::RecruitmentManage->value)->where('is_active', true)->get()
            ->reject(fn (User $u): bool => $u->id === $event->authorUserId);

        $this->notifier->send($hr, $this->message($candidate, 'recruitment_notes_added'));
    }

    private function toHead(string $candidateId, string $kind): void
    {
        $candidate = Candidate::query()->with('department')->find($candidateId);
        $head = $candidate instanceof Candidate ? $this->access->headUser($candidate->department_id) : null;

        if ($candidate instanceof Candidate && $head instanceof User) {
            $this->notifier->send([$head], $this->message($candidate, $kind));
        }
    }

    private function message(Candidate $candidate, string $kind): NotificationMessage
    {
        return new NotificationMessage(
            kind: $kind,
            titleKey: "recruitment.notifications.{$kind}.title",
            bodyKey: "recruitment.notifications.{$kind}.body",
            params: [
                'candidate' => $candidate->full_name ?? '',
                'at' => $candidate->interview_at?->copy()->setTimezone(config()->string('app.timezone'))->format('Y-m-d H:i') ?? '',
            ],
            localizedParams: ['department' => ['ar' => $candidate->department->name_ar, 'en' => $candidate->department->name_en]],
            subjectType: 'candidate',
            subjectId: $candidate->id,
            urlPath: "/recruitment/candidates/{$candidate->id}",
        );
    }
}
