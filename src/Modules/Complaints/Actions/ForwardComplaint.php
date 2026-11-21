<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Complaints\Services\ComplaintRouter;
use Modules\Identity\Models\User;

/** The department manager forwards an open normal complaint to Administration & HR (they then lose access). */
final readonly class ForwardComplaint
{
    public function __construct(
        private ComplaintLock $locks,
        private ComplaintRouter $router,
        private ComplaintAccessLogger $log,
    ) {}

    public function handle(Complaint $complaint, User $manager): Complaint
    {
        return DB::transaction(function () use ($complaint, $manager): Complaint {
            $complaint = $this->locks->lock($complaint);
            $this->locks->require($manager, $complaint, ViewerRole::Handler);
            $this->locks->requireOpen($complaint);

            if ($complaint->channel !== ComplaintChannel::DepartmentManager) {
                throw ValidationException::withMessages(['complaint' => __('complaints.not_forwardable')]);
            }

            $channel = $this->router->channelFor($complaint, $complaint->level, ComplaintChannel::Hr);

            ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            $complaint->forceFill(['channel' => $channel, 'handler_user_id' => null, 'status' => ComplaintStatus::Open])->save();

            $complaint->levelChanges()->create([
                'from_level' => $complaint->level, 'to_level' => $complaint->level,
                'from_channel' => ComplaintChannel::DepartmentManager, 'to_channel' => $channel,
                'actor_user_id' => $manager->id, 'reason' => 'forwarded', 'occurred_at' => now(),
            ]);

            $this->log->record($complaint, $manager, ComplaintAccessAction::Forwarded, ['to' => $channel->value, 'as' => ViewerRole::Handler->value]);
            ComplaintRouted::dispatch($complaint->id, $manager->id);

            return $complaint;
        });
    }
}
