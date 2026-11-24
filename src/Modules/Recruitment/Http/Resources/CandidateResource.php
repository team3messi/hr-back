<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Services\CandidateAccess;

/**
 * A candidate. HR sees everything; the hiring head (R1, Q5) never gets `phone`, `email` or `rejection_note` (the keys
 * are absent). After the purge (R7) the personal fields are null (`purged_at` set).
 *
 * @mixin Candidate
 */
final class CandidateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $access = app(CandidateAccess::class);
        $manages = $user instanceof User && $access->manages($user);
        $heads = $user instanceof User && $access->heads($user, $this->resource);
        $open = ! $this->resource->isReadOnly();

        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'phone' => $this->when($manages, fn (): ?string => $this->phone),
            'email' => $this->when($manages, fn (): ?string => $this->email),
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $this->department->id, 'name' => $this->department->name]),
            'job_title' => $this->whenLoaded('jobTitle', fn (): ?array => $this->jobTitle === null ? null : ['id' => $this->jobTitle->id, 'name' => $this->jobTitle->name]),
            /** @var 'referral'|'advert'|'other' */
            'source' => $this->source->value,
            /** @var 'new'|'interview'|'accepted'|'rejected' */
            'stage' => $this->stage->value,
            'stage_changed_at' => $this->stage_changed_at?->toIso8601String(),
            'interview_at' => $this->interview_at?->toIso8601String(),
            /**
             * qualifications | experience | salary_expectation | position_filled | withdrew | other
             *
             * @var 'qualifications'|'experience'|'salary_expectation'|'position_filled'|'withdrew'|'other'|null
             */
            'rejection_reason' => $this->rejection_reason?->value,
            'rejection_note' => $this->when($manages, fn (): ?string => $this->rejection_note),
            'has_cv' => $this->cv_path !== null,
            'converted_employee_id' => $this->converted_employee_id,
            'purged_at' => $this->purged_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            /** Stage history (kept by the purge). */
            'stage_history' => $this->whenLoaded('stageEvents', fn (): array => $this->stageHistory()),
            /** What the viewer may do now (the same checks as the endpoints). */
            'abilities' => [
                'update' => $manages && $open,
                'change_stage' => $manages && $open && $this->stage !== CandidateStage::Rejected,
                'add_interview_note' => ($manages || $heads) && $open,
                'add_general_note' => $manages && $open,
                'view_general_notes' => $manages,
                'upload_cv' => $manages && $open,
                'download_cv' => ($manages || $heads) && $this->cv_path !== null,
                'convert' => $manages && $open && $this->stage === CandidateStage::Accepted
                    && $user->can('create', Employee::class),
            ],
        ];
    }

    /** @return list<array{from: string|null, to: string, at: string}> */
    private function stageHistory(): array
    {
        $history = [];

        foreach ($this->stageEvents as $event) {
            $history[] = ['from' => $event->from_stage?->value, 'to' => $event->to_stage->value, 'at' => $event->occurred_at->toIso8601String()];
        }

        return $history;
    }
}
