<?php

declare(strict_types=1);

namespace Modules\Recruitment\Services;

use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Models\CandidateNote;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * The ONE place that writes candidates to the (append-only) audit log. Owner Q3 (b), 2026-11-23: who / what / which
 * fields changed, NEVER a personal value or note text (name, phone, email, CV, rejection note, note body), so after
 * the R7 purge nothing personal is left anywhere. Non-personal values (department, job title, source, stage, dates,
 * rejection category, converted employee) are logged as usual.
 */
final readonly class CandidateAudit
{
    /** Attributes whose VALUES are never logged (only their names). */
    public const array PERSONAL = ['full_name', 'phone', 'email', 'cv_path', 'cv_original_name', 'rejection_note'];

    public function __construct(private AuditLogger $audit) {}

    public function created(Candidate $candidate, string $actorUserId): void
    {
        $this->audit->record(AuditAction::Created, $candidate, new: $this->safe($candidate->getAttributes()), meta: [
            'fields' => array_keys(array_filter($candidate->getAttributes(), fn (mixed $v): bool => $v !== null)),
        ], actorUserId: $actorUserId);
    }

    /**
     * A change: the changed field names, and the old / new values of the non-personal ones.
     *
     * @param  array<string, mixed>  $original  the attributes before the change
     */
    public function updated(Candidate $candidate, array $original, string $actorUserId, AuditAction $action = AuditAction::Updated): void
    {
        $changed = array_keys($candidate->getChanges());
        $changed = array_values(array_diff($changed, ['updated_at']));

        if ($changed === []) {
            return;
        }

        $this->audit->record(
            $action,
            $candidate,
            old: $this->safe(array_intersect_key($original, array_flip($changed))),
            new: $this->safe(array_intersect_key($candidate->getAttributes(), array_flip($changed))),
            meta: ['fields' => $changed],
            actorUserId: $actorUserId,
        );
    }

    /** A note was added: its kind and id only (never the text). */
    public function noteAdded(Candidate $candidate, CandidateNote $note, string $actorUserId): void
    {
        $this->audit->record(AuditAction::CandidateNoteAdded, $candidate, meta: ['note_id' => $note->id, 'kind' => $note->kind->value], actorUserId: $actorUserId);
    }

    /** @param  array<string, mixed>  $meta  ids / counts only */
    public function event(AuditAction $action, Candidate $candidate, array $meta, ?string $actorUserId): void
    {
        $this->audit->record($action, $candidate, meta: $meta, actorUserId: $actorUserId);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function safe(array $values): array
    {
        return array_diff_key($values, array_flip([...self::PERSONAL, 'created_at', 'updated_at']));
    }
}
