<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Events\ComplaintOverdue;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintRouter;
use Modules\Complaints\Services\ComplaintSettings;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Throwable;

/**
 * CP2 (scheduled hourly, complaints:process-overdue): open complaints past due_at.
 *  - normal / confidential → escalated ONCE inside HR: the channel becomes HR (a normal
 *    complaint leaves the department manager) and the designated Admin & HR director becomes the handler. NEVER the CEO.
 *  - very confidential / against the CEO → a single reminder to their handlers (never escalated).
 * One complaint per transaction (SKIP LOCKED); a failing complaint is reported without stopping the others.
 */
final readonly class ProcessOverdueComplaints
{
    public function __construct(
        private ComplaintRouter $router,
        private ComplaintSettings $settings,
        private ComplaintVisibilityService $visibility,
        private ComplaintAccessLogger $log,
        private PreviewComplaintLevel $preview,
    ) {}

    /** @return array{escalated: int, reminded: int, failed: int} */
    public function handle(): array
    {
        $counts = ['escalated' => 0, 'reminded' => 0, 'failed' => 0];

        $ids = Complaint::query()
            ->where('status', '!=', ComplaintStatus::Closed->value)
            ->where('due_at', '<=', now())
            ->where(fn ($query) => $query
                ->where(fn ($escalate) => $escalate->whereIn('level', [ComplaintLevel::Normal->value, ComplaintLevel::Confidential->value])->whereNull('escalated_at'))
                ->orWhere(fn ($remind) => $remind->whereIn('level', [ComplaintLevel::VeryConfidential->value, ComplaintLevel::CeoAccused->value])->whereNull('reminded_at')))
            ->orderBy('due_at')
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $result = DB::transaction(fn (): ?string => $this->process($id));

                if ($result !== null) {
                    $counts[$result]++;
                }
            } catch (Throwable $e) {
                report($e);
                $counts['failed']++;
            }
        }

        return $counts;
    }

    /** @return 'escalated'|'reminded'|null */
    private function process(string $id): ?string
    {
        $complaint = Complaint::query()
            ->with(['parties.department', 'routingDepartment', 'complainant'])
            ->whereKey($id)
            ->where('status', '!=', ComplaintStatus::Closed->value)
            ->lock('for update skip locked')
            ->first();

        if ($complaint === null || $complaint->due_at === null || $complaint->due_at->isFuture()) {
            return null;
        }

        if (in_array($complaint->level, [ComplaintLevel::VeryConfidential, ComplaintLevel::CeoAccused], true)) {
            if ($complaint->reminded_at !== null) {
                return null;
            }

            $complaint->forceFill(['reminded_at' => now()])->save();
            ComplaintOverdue::dispatch($complaint->id);

            return 'reminded';
        }

        if ($complaint->escalated_at !== null) {
            return null;
        }

        $from = $complaint->channel;
        $fromLevel = $complaint->level;
        // G-09 / H-06: re-check the forced level first (raise only): an accused who joined HR, the Deputy or the CEO
        // since filing takes the complaint out of HR's reach.
        $level = $this->preview->liveLevel($complaint);
        $raisedOut = $level->isAbove(ComplaintLevel::Confidential);
        $channel = $raisedOut
            ? $this->router->channelFor($complaint, $level)
            : $this->router->channelFor($complaint, $level, ComplaintChannel::Hr);
        $director = $this->settings->director();

        $complaint->channel = $channel;
        $complaint->level = $level;
        $directorHandles = ! $raisedOut && $director !== null && in_array($director->id, array_map(fn ($user) => $user->id, $this->visibility->handlers($complaint)), true);

        ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);

        if ($directorHandles) {
            $complaint->assignments()->create(['user_id' => $director->id, 'assigned_by_user_id' => null, 'kind' => 'escalation', 'started_at' => now()]);
        }

        $complaint->forceFill([
            'level' => $level,
            'minimum_level' => ComplaintLevel::strictest($complaint->minimum_level, $level),
            'channel' => $channel,
            'escalated_at' => now(),
            'escalated_to_user_id' => $directorHandles ? $director->id : null,
            'handler_user_id' => $directorHandles ? $director->id : null,
            'status' => $directorHandles ? ComplaintStatus::InProgress : ComplaintStatus::Open,
        ])->save();

        $complaint->levelChanges()->create([
            'from_level' => $fromLevel, 'to_level' => $level, 'from_channel' => $from, 'to_channel' => $channel,
            'actor_user_id' => null, 'reason' => 'escalated', 'occurred_at' => now(),
        ]);

        $this->log->record($complaint, null, ComplaintAccessAction::Escalated, ['to_user_id' => $directorHandles ? $director->id : null]);
        ComplaintOverdue::dispatch($complaint->id);
        // The channel changed: the new pool needs attention and the manager's old notifications are purged.
        ComplaintRouted::dispatch($complaint->id);

        return 'escalated';
    }
}
