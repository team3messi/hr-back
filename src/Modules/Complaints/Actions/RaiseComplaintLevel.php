<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Models\ComplaintParty;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintLock;
use Modules\Complaints\Services\ComplaintRouter;
use Modules\Identity\Models\User;

/**
 * Raises the level of an open complaint (the complainant or a current handler), NEVER lowers it. The forced rules
 * are re-run live, so the result is never below what the accused require now; ceo_accused only with the CEO
 * accused. The earlier handlers lose access, counts and notifications at once (their past reads stay logged).
 */
final readonly class RaiseComplaintLevel
{
    public function __construct(
        private ComplaintLock $locks,
        private PreviewComplaintLevel $preview,
        private ComplaintRouter $router,
        private ComplaintAccessLogger $log,
    ) {}

    public function handle(Complaint $complaint, User $actor, ComplaintLevel $to): Complaint
    {
        return DB::transaction(function () use ($complaint, $actor, $to): Complaint {
            $complaint = $this->locks->lock($complaint);
            $this->locks->require($actor, $complaint, ViewerRole::Complainant, ViewerRole::Handler);
            $this->locks->requireOpen($complaint);

            if (! $to->isAbove($complaint->level)) {
                throw ValidationException::withMessages(['level' => __('complaints.raise_only')]);
            }

            if ($to === ComplaintLevel::CeoAccused && $complaint->minimum_level !== ComplaintLevel::CeoAccused) {
                throw ValidationException::withMessages(['level' => __('complaints.ceo_accused_only')]);
            }

            $accused = array_values($complaint->parties->map(fn (ComplaintParty $party): array => [
                'type' => $party->party_type,
                // The database CHECK guarantees exactly one of the two ids per party type.
                'id' => $party->employee_id ?? $party->department_id ?? throw new LogicException("Complaint party {$party->id} has no target."),
            ])->all());

            $as = $this->log->asOf($actor, $complaint); // before the raise takes a handler's access away
            $live = $this->liveMinimum($complaint, $accused);
            $level = ComplaintLevel::strictest($to, $live, $complaint->minimum_level);
            $from = ['level' => $complaint->level, 'channel' => $complaint->channel];
            $channel = $this->router->channelFor($complaint, $level);

            $this->endAssignment($complaint);
            $complaint->forceFill([
                'level' => $level,
                'minimum_level' => ComplaintLevel::strictest($live, $complaint->minimum_level),
                'channel' => $channel,
                'handler_user_id' => null,
                'status' => ComplaintStatus::Open,
            ])->save();

            $complaint->levelChanges()->create([
                'from_level' => $from['level'], 'to_level' => $level, 'from_channel' => $from['channel'], 'to_channel' => $channel,
                'actor_user_id' => $actor->id, 'reason' => 'raised', 'occurred_at' => now(),
            ]);

            $this->log->record($complaint, $actor, ComplaintAccessAction::LevelRaised, ['from' => $from['level']->value, 'to' => $level->value, 'as' => $as]);
            ComplaintRouted::dispatch($complaint->id, $actor->id);

            return $complaint;
        });
    }

    /** @param  list<array{type: ComplaintPartyType, id: string}>  $accused */
    private function liveMinimum(Complaint $complaint, array $accused): ComplaintLevel
    {
        try {
            return $this->preview->resolve($complaint->complainant, $accused)['minimum_level'];
        } catch (ValidationException) {
            // An accused employee left since filing: keep the frozen minimum.
            return $complaint->minimum_level;
        }
    }

    private function endAssignment(Complaint $complaint): void
    {
        ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);
    }
}
