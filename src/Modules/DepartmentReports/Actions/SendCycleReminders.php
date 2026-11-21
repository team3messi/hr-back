<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Events\DepartmentReminderDue;
use Modules\DepartmentReports\Events\EvaluationAcknowledgmentDue;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Services\CycleCalendar;
use Modules\DepartmentReports\Services\DepartmentCompletion;
use Modules\DepartmentReports\Services\ReportCompiler;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/**
 * performance:remind (every 15 minutes; acts on working days from performance_reminder_time, V14):
 *  - every incomplete department of an opened cycle: its DRAFT report is recompiled (attendance of the month's last
 *    day, incl. night shifts, is final only after the cycle opened) and its manager gets one reminder per day, from
 *    working day 1 and after the escalation too, until complete (M1, M8);
 *  - evaluations submitted N+ working days ago (performance_acknowledgment_reminder_working_days, default 2) and
 *    not acknowledged: ONE reminder to the employee (M3).
 */
final readonly class SendCycleReminders
{
    public function __construct(
        private CycleCalendar $calendar,
        private DepartmentCompletion $completion,
        private ReportCompiler $compiler,
    ) {}

    /** @return array{departments: int, acknowledgments: int} departments reminded (grouped per manager), acknowledgment reminders */
    public function handle(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();

        if (! $this->calendar->isWorkingDay($today) || $now->format('H:i') < $this->calendar->reminderTime()) {
            return ['departments' => 0, 'acknowledgments' => 0];
        }

        $candidates = DepartmentCycle::query()
            ->whereNull('completed_at')
            ->whereNotNull('manager_employee_id')
            ->where(fn ($q) => $q->whereNull('last_reminded_on')->orWhereDate('last_reminded_on', '<', $today->toDateString()))
            ->whereHas('cycle', fn ($q) => $q->whereNotNull('opened_at'))
            ->orderBy('id')
            ->get(['id', 'cycle_id', 'manager_employee_id']);

        $departments = 0;

        // One combined reminder per manager and cycle (a manager of several departments gets one message).
        foreach ($candidates->groupBy(fn (DepartmentCycle $c): string => $c->cycle_id.'|'.$c->manager_employee_id) as $group) {
            $first = $group->first();
            $managerId = $first?->manager_employee_id;

            if ($first === null || $managerId === null) {
                continue;
            }

            $departments += DB::transaction(function () use ($group, $today, $first, $managerId): int {
                $due = [];

                foreach ($group as $candidate) {
                    $cycle = $this->completion->recompute($candidate);
                    $this->compiler->compileReport($cycle->department, $cycle->cycle);

                    if ($cycle->isComplete() || $cycle->last_reminded_on?->toDateString() === $today->toDateString()) {
                        continue;
                    }

                    $cycle->forceFill(['last_reminded_on' => $today->toDateString()])->save();
                    $due[] = $cycle;
                }

                if ($due === []) {
                    return 0;
                }

                DepartmentReminderDue::dispatch($first->cycle_id, $managerId, array_map(fn (DepartmentCycle $c): string => $c->id, $due));

                return count($due);
            });
        }

        $acknowledgments = 0;

        $evaluations = EmployeeEvaluation::query()
            ->where('status', EvaluationStatus::Submitted)
            ->whereNull('acknowledged_at')
            ->whereNull('acknowledgment_reminded_at')
            ->whereNotNull('submitted_at')
            ->get(['id', 'submitted_at']);

        foreach ($evaluations as $evaluation) {
            $submitted = CarbonImmutable::parse($evaluation->submitted_at?->toDateString() ?? $today->toDateString());

            if ($this->calendar->deadlineAfter($submitted, $this->calendar->acknowledgmentReminderDays())->gt($today)) {
                continue;
            }

            $acknowledgments += DB::transaction(function () use ($evaluation): int {
                $locked = EmployeeEvaluation::query()->lockForUpdate()->findOrFail($evaluation->id);

                if ($locked->acknowledgment_reminded_at !== null || $locked->acknowledged_at !== null) {
                    return 0;
                }

                $locked->forceFill(['acknowledgment_reminded_at' => now()])->save();
                EvaluationAcknowledgmentDue::dispatch($locked->id);

                return 1;
            });
        }

        return ['departments' => $departments, 'acknowledgments' => $acknowledgments];
    }
}
