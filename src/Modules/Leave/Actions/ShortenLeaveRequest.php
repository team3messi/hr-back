<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Events\LeaveShortened;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Services\LeaveLock;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * HR shortens approved (or completed) day leave to a new end date on or after its start (E11). H-21: one person
 * removes only days from today on; refunding days already past is refused (it needs a second person). Termination
 * (E6, $user null) may end it anywhere. The days after the new end are refunded, original_ends_on keeps the first end date, the timeline gets a
 * 'shortened' event and the change is audited (leave_shortened). Also used at termination (E6, $user null).
 * Extending is a new request.
 */
final readonly class ShortenLeaveRequest
{
    public function __construct(
        private LeaveLock $lock,
        private ApprovalEngine $engine,
        private AuditLogger $audit,
    ) {}

    public function handle(LeaveRequest $request, CarbonImmutable $newEnd, ?User $user): LeaveRequest
    {
        DB::transaction(function () use ($request, $newEnd, $user): void {
            $this->lock->forEmployee($request->employee_id);
            $request->refresh();
            $newEnd = $newEnd->startOfDay();

            if (! in_array($request->status, [LeaveRequestStatus::Approved, LeaveRequestStatus::Completed], true)) {
                throw ValidationException::withMessages(['request' => __('leave.shorten_approved_only')]);
            }

            if ($request->leaveType->isHourly()) {
                throw ValidationException::withMessages(['ends_on' => __('leave.shorten_hourly')]);
            }

            if ($newEnd->lt($request->starts_on) || ! $newEnd->lt($request->ends_on)) {
                throw ValidationException::withMessages(['ends_on' => __('leave.shorten_range', [
                    'start' => $request->starts_on->toDateString(),
                    'end' => $request->ends_on->toDateString(),
                ])]);
            }

            // H-21: refunding days already taken is a second person's decision, never one HR user's alone.
            if ($user instanceof User && $newEnd->lt(CarbonImmutable::today()->subDay())) {
                throw ValidationException::withMessages(['ends_on' => __('leave.shorten_past_needs_second_person', [
                    'today' => CarbonImmutable::today()->toDateString(),
                ])]);
            }

            $from = $request->ends_on->toDateString();
            $refunded = $request->refundDays(after: $newEnd);
            $amount = round(array_sum(array_map(fn (LeaveRequestDay $d): float => $d->amount, $refunded)), 2);

            $request->forceFill([
                'ends_on' => $newEnd->toDateString(),
                'original_ends_on' => $request->original_ends_on ?? $from,
            ])->save();

            $change = ['old_end' => $from, 'new_end' => $newEnd->toDateString(), 'refunded' => $amount];
            $instance = $request->approvalInstance;

            if ($instance instanceof ApprovalInstance) {
                $this->engine->recordEvent($instance, ApprovalEventType::Shortened, $user, meta: $change);
            }

            $this->audit->record(AuditAction::LeaveShortened, $request, new: $change, actorUserId: $user?->id);

            $id = $request->id;
            DB::afterCommit(fn () => Event::dispatch(new LeaveShortened($id, $from)));
        });

        return $request->refresh()->load(ShowLeaveRequest::RELATIONS);
    }
}
