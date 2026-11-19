<?php

declare(strict_types=1);

namespace Modules\Leave\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Calendar\Models\Holiday;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Leave\Actions\HandleEmployeeTermination;
use Modules\Leave\Actions\RefundNonWorkingDays;
use Modules\Leave\Events\LeaveAttachmentMissing;
use Modules\Leave\Models\LeaveRequest;
use Modules\Shared\Events\SettingChanged;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * Leave reactions to other modules:
 *  - Holiday saved / weekend setting changed → refund days that are no longer working days (E4), after commit;
 *  - EmployeeTerminated → cancel / shorten leave (E6);
 *  - StepActivated on the final role step of a leave request missing its required attachment →
 *    LeaveAttachmentMissing (E5 reminder; the final approval itself is refused in onFinalApproval).
 */
final readonly class LeaveEventSubscriber
{
    public function __construct(
        private RefundNonWorkingDays $refunds,
        private HandleEmployeeTermination $termination,
    ) {}

    public function holidaySaved(Holiday $holiday): void
    {
        $from = $holiday->starts_on->toDateString();
        $to = $holiday->repeats_yearly ? null : $holiday->ends_on->toDateString();

        DB::afterCommit(fn () => $this->refunds->handle($from, $to, 'holiday'));
    }

    /** Dispatched by Settings after commit and after its cache is cleared, so the new weekend is in effect. */
    public function settingChanged(SettingChanged $event): void
    {
        if ($event->key === 'weekend_days') {
            $this->refunds->handle(null, null, 'weekend');
        }
    }

    public function employeeTerminated(EmployeeTerminated $event): void
    {
        $this->termination->handle($event->employeeId, CarbonImmutable::parse($event->terminatedAt));
    }

    public function stepActivated(StepActivated $event): void
    {
        $step = ApprovalInstanceStep::query()->with('instance')->find($event->stepId);
        $request = $step?->instance->subject;

        if (! $step instanceof ApprovalInstanceStep || ! $request instanceof LeaveRequest || $step->approver_kind !== ApproverKind::Role) {
            return;
        }

        $isFinal = ! $step->instance->steps()->where('position', '>', $step->position)->exists();

        if ($isFinal && $request->isMissingRequiredAttachment()) {
            Event::dispatch(new LeaveAttachmentMissing($request->id));
        }
    }
}
