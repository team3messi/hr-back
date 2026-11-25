<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAssignment;
use Modules\Complaints\Notifications\ComplaintNotifier;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * V30 (decided 2026-11-24): an accused who later takes the CEO seat. Every open complaint naming the new CEO (as an
 * accused employee, or a department they manage) moves to the Deputy CEO alone: the CEO never handles a complaint
 * about themselves, and their delegates or managers lose it. The level is kept; the current assignment ends. System
 * actor; a level-change row (reason `seat_change`, to_channel deputy_ceo) and a complaint_access_logs row; the usual
 * routing notices follow. Also when the CEO becomes the manager of an accused department (L-V30a, reason
 * `ceo_became_manager`, run after the manager change). Idempotent: complaints already with the Deputy are left alone; a holder without the ceo
 * role (e.g. the Deputy seat) changes nothing.
 * RA-3 (decided 2026-11-25): a complaint the Deputy CEO filed or is a party to is NOT moved (the Deputy could not
 * handle it); it stays in its current channel, where the new CEO, as a party, still never sees it. Left in the CEO
 * channel with no eligible handler, it waits there and the content-free "no eligible handler" alert goes out (V22,
 * ComplaintNotifier::alertUnhandled, once per complaint).
 */
final readonly class MoveComplaintsToDeputyOnCeoSeat
{
    public function __construct(
        private ComplaintAccessLogger $log,
        private ComplaintVisibilityService $visibility,
        private ComplaintNotifier $notifier,
    ) {}

    /**
     * @param  string  $reason  `seat_change` (the accused took the CEO seat) or `ceo_became_manager` (L-V30a: the CEO
     *                          became the manager of an accused department)
     * @return int complaints moved
     */
    public function handle(User $holder, string $reason = 'seat_change'): int
    {
        $employeeId = $holder->employee_id;

        if ($employeeId === null || ! $holder->hasRole(Role::Ceo->value)) {
            return 0;
        }

        $departments = Department::query()->where('manager_employee_id', $employeeId)->pluck('id')->all();

        $ids = Complaint::query()
            ->where('status', '!=', ComplaintStatus::Closed->value)
            ->where('channel', '!=', ComplaintChannel::DeputyCeo->value)
            ->whereHas('parties', fn (Builder $parties) => $parties
                ->where(fn (Builder $named) => $named
                    ->where(fn (Builder $q) => $q->where('party_type', ComplaintPartyType::Employee->value)->where('employee_id', $employeeId))
                    ->orWhere(fn (Builder $q) => $q->where('party_type', ComplaintPartyType::Department->value)->whereIn('department_id', $departments))))
            ->pluck('id');

        $moved = 0;
        $stays = [];

        foreach ($ids as $id) {
            $moved += DB::transaction(function () use ($id, $reason, &$stays): int {
                $complaint = Complaint::query()->whereKey($id)->lockForUpdate()->first();

                if (! $complaint instanceof Complaint || $complaint->status === ComplaintStatus::Closed || $complaint->channel === ComplaintChannel::DeputyCeo
                    || $this->deputyIsInvolved($complaint)) {
                    if ($complaint instanceof Complaint && $complaint->channel === ComplaintChannel::Ceo) {
                        $stays[] = $complaint->id;
                    }

                    return 0;
                }

                $from = $complaint->channel;
                ComplaintAssignment::query()->where('complaint_id', $complaint->id)->whereNull('ended_at')->update(['ended_at' => now()]);
                $complaint->forceFill(['channel' => ComplaintChannel::DeputyCeo, 'handler_user_id' => null, 'status' => ComplaintStatus::Open])->save();

                $complaint->levelChanges()->create([
                    'from_level' => $complaint->level, 'to_level' => $complaint->level,
                    'from_channel' => $from, 'to_channel' => ComplaintChannel::DeputyCeo,
                    'actor_user_id' => null, 'reason' => $reason, 'occurred_at' => now(),
                ]);

                $this->log->record($complaint, null, ComplaintAccessAction::Rerouted, ['to' => ComplaintChannel::DeputyCeo->value]);
                ComplaintRouted::dispatch($complaint->id);

                return 1;
            });
        }

        foreach ($stays as $id) {
            $complaint = Complaint::query()->with('parties.department')->find($id);

            if ($complaint instanceof Complaint && $this->visibility->handlers($complaint) === []) {
                $this->notifier->alertUnhandled($complaint);
            }
        }

        return $moved;
    }

    /** RA-3: whether a Deputy CEO seat holder filed the complaint or is one of its parties. */
    private function deputyIsInvolved(Complaint $complaint): bool
    {
        $complaint->loadMissing('parties.department');

        foreach (User::query()->role(Role::DeputyCeo->value)->with('employee')->get() as $deputy) {
            if (($deputy->employee_id !== null && $deputy->employee_id === $complaint->complainant_employee_id)
                || $this->visibility->isParty($deputy, $complaint)) {
                return true;
            }
        }

        return false;
    }
}
