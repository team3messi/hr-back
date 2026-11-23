<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceComment;
use Modules\Correspondence\Services\CorrespondenceAudit;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;

/** CO4: HR or an active assignee comments on an open letter (a closed one is read-only). Audited. */
final readonly class AddCorrespondenceComment
{
    public function __construct(private CorrespondenceAudit $audit) {}

    public function handle(User $user, Correspondence $letter, string $body): CorrespondenceComment
    {
        return DB::transaction(function () use ($user, $letter, $body): CorrespondenceComment {
            $locked = Correspondence::query()->whereKey($letter->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ValidationException::withMessages(['correspondence' => __('correspondence.closed_read_only')]);
            }

            $comment = CorrespondenceComment::query()->create(['correspondence_id' => $locked->id, 'author_user_id' => $user->id, 'body' => $body]);
            $this->audit->record(AuditAction::CorrespondenceCommentAdded, $locked, new: ['body' => $body], meta: ['comment_id' => $comment->id]);

            return $comment;
        });
    }
}
