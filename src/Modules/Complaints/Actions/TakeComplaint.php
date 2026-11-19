<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Identity\Models\User;

/** A current handler takes an open complaint (it becomes "in progress", assigned to them). */
final readonly class TakeComplaint
{
    public function __construct(
        private ComplaintLock $locks,
        private ComplaintAccessLogger $log,
    ) {}

    public function handle(Complaint $complaint, User $handler): Complaint
    {
        return DB::transaction(function () use ($complaint, $handler): Complaint {
            $complaint = $this->locks->lock($complaint);
            $this->locks->require($handler, $complaint, ViewerRole::Handler);
            $this->locks->requireOpen($complaint);

            if ($complaint->handler_user_id === $handler->id) {
                return $complaint;
            }

            ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            $complaint->assignments()->create(['user_id' => $handler->id, 'assigned_by_user_id' => $handler->id, 'kind' => 'taken', 'started_at' => now()]);
            $complaint->forceFill(['handler_user_id' => $handler->id, 'status' => ComplaintStatus::InProgress])->save();

            $this->log->record($complaint, $handler, ComplaintAccessAction::Taken);

            return $complaint;
        });
    }
}
