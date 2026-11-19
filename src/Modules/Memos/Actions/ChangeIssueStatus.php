<?php

declare(strict_types=1);

namespace Modules\Memos\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\IssueStatus;
use Modules\Memos\Events\IssueStatusChanged;
use Modules\Memos\Models\Issue;

/** Administration moves an issue (decision #18); a note is required to close it; history kept; reporter notified. */
final class ChangeIssueStatus
{
    public function handle(Issue $issue, IssueStatus $to, ?string $note, User $actor): Issue
    {
        return DB::transaction(function () use ($issue, $to, $note, $actor): Issue {
            $locked = Issue::query()->lockForUpdate()->findOrFail($issue->id);
            $from = $locked->status;

            if (! $from->canMoveTo($to)) {
                throw ValidationException::withMessages(['status' => __('memos.invalid_issue_status')]);
            }

            if ($to === IssueStatus::Closed && ($note === null || trim($note) === '')) {
                throw ValidationException::withMessages(['note' => __('memos.close_note_required')]);
            }

            $locked->update([
                'status' => $to,
                'status_note' => $note,
                'handled_by_user_id' => $actor->id,
                'resolved_at' => $to->isFinal() ? now() : null,
            ]);
            $locked->statusChanges()->create(['from_status' => $from, 'to_status' => $to, 'note' => $note, 'changed_by_user_id' => $actor->id, 'created_at' => now()]);

            IssueStatusChanged::dispatch($locked->id);

            return $locked->load('statusChanges');
        });
    }
}
