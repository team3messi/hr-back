<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Events\LeaveRefunded;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Services\LeaveLock;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * E4: after a holiday is added or the weekend changes, active days of pending and approved working-day leave
 * (hourly included) that are no longer company working days are refunded automatically. Calendar-day leave
 * (maternity) is not affected. Per request: under the employee's leave lock, a 'refunded' timeline event
 * {dates, amount, reason}, and LeaveRefunded after commit (employee and HR notified). A fully refunded
 * request keeps its status with amount 0 (owner decision).
 * H-28: only days from today on are refunded. A holiday or weekend change on a past date never gives back leave
 * already taken (attendance recalculates); a real mistake is fixed by a manual balance adjustment by another HR member.
 */
final readonly class RefundNonWorkingDays
{
    public function __construct(
        private WorkCalendar $calendar,
        private LeaveLock $lock,
        private ApprovalEngine $engine,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $from  Y-m-d, null = from today (never earlier: H-28)
     * @param  string|null  $to  Y-m-d, null = no upper bound
     * @param  string  $reason  holiday | weekend
     * @return int number of requests refunded
     */
    public function handle(?string $from, ?string $to, string $reason): int
    {
        $today = CarbonImmutable::today()->toDateString();
        $from = $from === null || $from < $today ? $today : $from;

        if ($to !== null && $to < $from) {
            return 0;
        }

        $requestIds = LeaveRequestDay::query()
            ->where('is_active', true)
            ->whereDate('date', '>=', $from)
            ->when($to !== null, fn ($q) => $q->whereDate('date', '<=', $to))
            ->whereHas('request', fn ($q) => $q->whereIn('status', [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved]))
            ->whereHas('leaveType', fn ($q) => $q->where('counting', LeaveCounting::WorkingDays))
            ->distinct()
            ->pluck('leave_request_id')
            ->all();

        $refunded = 0;

        foreach ($requestIds as $requestId) {
            if (is_string($requestId) && $this->refund($requestId, $reason)) {
                $refunded++;
            }
        }

        return $refunded;
    }

    private function refund(string $requestId, string $reason): bool
    {
        return DB::transaction(function () use ($requestId, $reason): bool {
            $request = LeaveRequest::query()->findOrFail($requestId);
            $this->lock->forEmployee($request->employee_id);
            $request->refresh();

            if (! in_array($request->status, [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved], true)) {
                return false;
            }

            $days = $request->days()->where('is_active', true)->whereDate('date', '>=', CarbonImmutable::today()->toDateString())->get();

            if ($days->isEmpty()) {
                return false;
            }

            $first = CarbonImmutable::parse($days->min(fn (LeaveRequestDay $d): string => $d->date->toDateString()));
            $last = CarbonImmutable::parse($days->max(fn (LeaveRequestDay $d): string => $d->date->toDateString()));
            $nonWorking = [];

            foreach ($this->calendar->daysBetween($first, $last) as $day) {
                if (! $day['is_working_day']) {
                    $nonWorking[] = $day['date']->toDateString();
                }
            }

            $dates = array_values($days->filter(fn (LeaveRequestDay $d): bool => in_array($d->date->toDateString(), $nonWorking, true))
                ->map(fn (LeaveRequestDay $d): string => $d->date->toDateString())
                ->all());

            if ($dates === []) {
                return false;
            }

            $removed = $request->refundDays(dates: $dates);
            $amount = round(array_sum(array_map(fn (LeaveRequestDay $d): float => $d->amount, $removed)), 2);
            $instance = $request->approvalInstance;

            if ($instance instanceof ApprovalInstance) {
                $this->engine->recordEvent($instance, ApprovalEventType::Refunded, null, meta: ['dates' => $dates, 'amount' => $amount, 'reason' => $reason]);
            } else {
                // P-A02: recorded leave has no timeline; the refund is audited on the leave itself.
                $this->audit->record(AuditAction::Updated, $request, meta: ['operation' => 'leave_refunded', 'days' => $dates, 'amount' => $amount, 'reason' => $reason]);
            }

            $id = $request->id;
            DB::afterCommit(fn () => Event::dispatch(new LeaveRefunded($id, $dates, $amount, $reason)));

            return true;
        });
    }
}
