<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Models\User;

/** A current handler assigns an open complaint to another current handler of the same channel. */
final readonly class AssignComplaint
{
    public function __construct(
        private ComplaintLock $locks,
        private ComplaintVisibilityService $visibility,
        private ComplaintAccessLogger $log,
    ) {}

    public function handle(Complaint $complaint, User $actor, User $assignee): Complaint
    {
        return DB::transaction(function () use ($complaint, $actor, $assignee): Complaint {
            $complaint = $this->locks->lock($complaint);
            $this->locks->require($actor, $complaint, ViewerRole::Handler);
            $this->locks->requireOpen($complaint);

            if ($this->visibility->viewerRole($assignee, $complaint) !== ViewerRole::Handler) {
                throw ValidationException::withMessages(['user_id' => __('complaints.assignee_not_handler')]);
            }

            ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            $complaint->assignments()->create(['user_id' => $assignee->id, 'assigned_by_user_id' => $actor->id, 'kind' => 'assigned', 'started_at' => now()]);
            $complaint->forceFill(['handler_user_id' => $assignee->id, 'status' => ComplaintStatus::InProgress])->save();

            $this->log->record($complaint, $actor, ComplaintAccessAction::Assigned, ['assignee_user_id' => $assignee->id]);
            ComplaintRouted::dispatch($complaint->id, $actor->id);

            return $complaint;
        });
    }
}
