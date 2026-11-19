<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Events\ComplaintClosed;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Identity\Models\User;

/**
 * A current handler closes the complaint with a closing note (required) in ONE update (a closed complaint can never
 * change again, CP3), optionally disclosing the outcome to chosen accused people / the accused's manager.
 */
final readonly class CloseComplaint
{
    public function __construct(
        private ComplaintLock $locks,
        private DiscloseComplaint $disclose,
        private ComplaintAccessLogger $log,
    ) {}

    /** @param  list<string>  $discloseToEmployeeIds */
    public function handle(Complaint $complaint, User $actor, string $closingNote, array $discloseToEmployeeIds = []): Complaint
    {
        if (trim($closingNote) === '') {
            throw ValidationException::withMessages(['closing_note' => __('complaints.closing_note_required')]);
        }

        return DB::transaction(function () use ($complaint, $actor, $closingNote, $discloseToEmployeeIds): Complaint {
            $complaint = $this->locks->lock($complaint);
            $this->locks->require($actor, $complaint, ViewerRole::Handler);
            $this->locks->requireOpen($complaint);

            ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            $complaint->forceFill([
                'status' => ComplaintStatus::Closed,
                'closed_at' => now(),
                'closed_by_user_id' => $actor->id,
                'closing_note' => $closingNote,
                'handler_user_id' => $complaint->handler_user_id ?? $actor->id,
            ])->save();

            $this->log->record($complaint, $actor, ComplaintAccessAction::Closed);
            ComplaintClosed::dispatch($complaint->id, $actor->id);

            if ($discloseToEmployeeIds !== []) {
                $this->disclose->apply($complaint, $actor, $discloseToEmployeeIds);
            }

            return $complaint;
        });
    }
}
