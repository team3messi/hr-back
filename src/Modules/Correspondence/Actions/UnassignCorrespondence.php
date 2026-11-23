<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAssignee;
use Modules\Correspondence\Services\CorrespondenceAudit;
use Modules\Correspondence\Services\LetterStatus;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;

/**
 * CO2: HR removes assignees; their access ends at once (the row stays as history). Removing the last assignee of an
 * `assigned` letter makes it `registered` again (an in-progress letter stays in progress). Ids not assigned are ignored.
 * Audited.
 */
final readonly class UnassignCorrespondence
{
    public function __construct(private LetterStatus $status, private CorrespondenceAudit $audit) {}

    /** @param  list<string>  $userIds */
    public function handle(User $actor, Correspondence $letter, array $userIds): Correspondence
    {
        return DB::transaction(function () use ($actor, $letter, $userIds): Correspondence {
            $locked = Correspondence::query()->whereKey($letter->id)->lockForUpdate()->firstOrFail();

            $removed = CorrespondenceAssignee::query()->where('correspondence_id', $locked->id)->whereNull('removed_at')
                ->whereIn('user_id', $userIds)->pluck('user_id')->all();

            if ($removed === []) {
                return $locked;
            }

            CorrespondenceAssignee::query()->where('correspondence_id', $locked->id)->whereNull('removed_at')->whereIn('user_id', $removed)
                ->update(['removed_at' => now(), 'removed_by_user_id' => $actor->id, 'updated_at' => now()]);

            $left = CorrespondenceAssignee::query()->where('correspondence_id', $locked->id)->whereNull('removed_at')->exists();

            if (! $left && $locked->status === CorrespondenceStatus::Assigned) {
                $this->status->move($locked, CorrespondenceStatus::Registered, $actor);
            }

            $this->audit->record(AuditAction::CorrespondenceUnassigned, $locked, meta: ['user_ids' => $removed]);

            return $locked;
        });
    }
}
