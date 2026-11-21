<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintRouter;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Organization\Models\Department;

/**
 * G-07 / G-40 (H-03): a department manager changed. Every open department-manager complaint whose routing walk passes
 * through that department and no longer ends at the manager FROZEN at filing (or that has none recorded: legacy) moves
 * to HR at once. The new manager never gains access to it. System actor; a level-change row (reason `rerouted`) and a
 * complaint_access_logs row are written; the usual routing notices follow.
 */
final readonly class RerouteComplaintsOnManagerChange
{
    public function __construct(
        private ComplaintRouter $router,
        private ComplaintVisibilityService $visibility,
        private ComplaintAccessLogger $log,
        private PreviewComplaintLevel $preview,
    ) {}

    /** @return int complaints rerouted */
    public function handle(Department $department): int
    {
        $rerouted = 0;
        $subtree = $department->subtreeIds();

        $ids = Complaint::query()
            ->where('status', '!=', ComplaintStatus::Closed->value)
            ->where('channel', ComplaintChannel::DepartmentManager->value)
            ->whereIn('routing_department_id', $subtree)
            ->pluck('id');

        foreach ($ids as $id) {
            $rerouted += DB::transaction(function () use ($id): int {
                $complaint = Complaint::query()->with(['parties.department', 'routingDepartment', 'complainant'])
                    ->whereKey($id)->lockForUpdate()->first();

                if (! $complaint instanceof Complaint || $complaint->channel !== ComplaintChannel::DepartmentManager
                    || $complaint->status === ComplaintStatus::Closed) {
                    return 0;
                }

                $walk = $this->visibility->walkRoutingManager($complaint);

                if ($complaint->routing_manager_employee_id !== null && $walk?->id === $complaint->routing_manager_employee_id) {
                    return 0; // still the frozen manager
                }

                // G-09: a reroute is a forward in all but name: re-check the forced level first (raise only).
                $from = $complaint->level;
                $level = $this->preview->liveLevel($complaint);
                $channel = $level->isAbove(ComplaintLevel::Confidential)
                    ? $this->router->channelFor($complaint, $level)
                    : $this->router->channelFor($complaint, $level, ComplaintChannel::Hr);

                ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);
                $complaint->forceFill([
                    'level' => $level,
                    'minimum_level' => ComplaintLevel::strictest($complaint->minimum_level, $level),
                    'channel' => $channel, 'handler_user_id' => null, 'status' => ComplaintStatus::Open,
                ])->save();

                $complaint->levelChanges()->create([
                    'from_level' => $from, 'to_level' => $level,
                    'from_channel' => ComplaintChannel::DepartmentManager, 'to_channel' => $channel,
                    'actor_user_id' => null, 'reason' => 'rerouted', 'occurred_at' => now(),
                ]);

                $this->log->record($complaint, null, ComplaintAccessAction::Rerouted, ['to' => $channel->value]);
                ComplaintRouted::dispatch($complaint->id);

                return 1;
            });
        }

        return $rerouted;
    }
}
