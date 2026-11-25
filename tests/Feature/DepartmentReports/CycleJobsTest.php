<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\DepartmentReports\Actions\EscalateLateDepartments;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;
use Modules\DepartmentReports\Actions\SendCycleReminders;
use Modules\DepartmentReports\Actions\SendMonthEndAlert;
use Modules\DepartmentReports\Actions\TriggerYearEndSummaries;
use Modules\DepartmentReports\Events\DepartmentReminderDue;
use Modules\DepartmentReports\Events\DepartmentsEscalated;
use Modules\DepartmentReports\Events\EvaluationAcknowledgmentDue;
use Modules\DepartmentReports\Events\MonthEndAlertDue;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\PerformanceCycle;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/DepartmentReportsHelpers.php';

/*
| November 2026: Mon 30 is the last working day (weekend = Friday). December: WD1 Tue 1, WD2 Wed 2, WD3 Thu 3
| (deadline), Fri 4 weekend, so the escalation day ("day 4") is Sat 5.
*/

beforeEach(function () {
    Event::fake([MonthEndAlertDue::class, DepartmentReminderDue::class, DepartmentsEscalated::class, EvaluationAcknowledgmentDue::class]);
    $this->s = drSetup();
});

function drOpen(): PerformanceCycle
{
    test()->travelTo('2026-12-01 00:30:00');
    $cycle = app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());
    expect($cycle)->not->toBeNull();

    return $cycle;
}

it('sends the combined month-end alert once, on the last working day from the alert time', function () {
    $alert = app(SendMonthEndAlert::class);

    expect($alert->handle(CarbonImmutable::parse('2026-11-27 11:00')))->toBe(0)   // not the last working day
        ->and($alert->handle(CarbonImmutable::parse('2026-11-30 09:59')))->toBe(0);  // before 10:00

    $this->travelTo('2026-11-30 10:00:00');
    expect($alert->handle(CarbonImmutable::now()))->toBe(1)
        ->and($alert->handle(CarbonImmutable::now()->addMinutes(15)))->toBe(0);

    Event::assertDispatchedTimes(MonthEndAlertDue::class, 1);
    Event::assertDispatched(MonthEndAlertDue::class, fn (MonthEndAlertDue $e) => $e->managerEmployeeId === $this->s['manager']->id
        && $e->departmentIds === [$this->s['department']->id] && $e->evaluationsToDo === 1);

    $cycle = PerformanceCycle::query()->where(['year' => 2026, 'month' => 11])->sole();
    expect($cycle->month_end_alerted_at)->not->toBeNull()
        ->and($cycle->opened_at)->toBeNull()
        ->and($cycle->deadline_on->toDateString())->toBe('2026-12-03')
        ->and($cycle->escalation_on->toDateString())->toBe('2026-12-05');
});

it('opens last month\'s cycle once: forms, the department cycle and its compiled draft report', function () {
    $cycle = drOpen();

    expect($cycle->month)->toBe(11)
        ->and(EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->count())->toBeGreaterThanOrEqual(1);

    $departmentCycle = DepartmentCycle::query()->where('cycle_id', $cycle->id)->sole();
    expect($departmentCycle->department_id)->toBe($this->s['department']->id)
        ->and($departmentCycle->manager_employee_id)->toBe($this->s['manager']->id)
        ->and($departmentCycle->evaluations_total)->toBe(1)
        ->and($departmentCycle->evaluations_submitted)->toBe(0)
        ->and($departmentCycle->completed_at)->toBeNull();

    $report = DepartmentReport::query()->where('cycle_id', $cycle->id)->sole();
    expect($report->status)->toBe(DepartmentReport::DRAFT)
        ->and($report->data['order'])->toBe(['attendance', 'leave', 'pending_requests', 'evaluations', 'custody', 'circulars'])
        ->and($report->data['sections']['evaluations'])->toMatchArray(['total' => 2, 'submitted' => 0, 'remaining' => 2]) // the manager's own form (Administration) is in the department too
        ->and(count($report->data['sections']['attendance']['employees']))->toBe(2);

    expect(app(OpenPerformanceCycle::class)->handle(CarbonImmutable::parse('2026-12-02')))->toBeNull()
        ->and(DepartmentCycle::query()->count())->toBe(1);
});

it('completes a department only when both the evaluations and the report are submitted, and follows reopening', function () {
    $cycle = drOpen();
    $departmentCycle = DepartmentCycle::query()->where('cycle_id', $cycle->id)->sole();

    drFinishEvaluations($this->s['manager'], $this->s['managerUser']);
    expect($departmentCycle->refresh()->evaluations_submitted)->toBe(1)
        ->and($departmentCycle->completed_at)->toBeNull();

    $report = DepartmentReport::query()->where('cycle_id', $cycle->id)->sole();
    $this->actingAs($this->s['managerUser'])->postJson("/api/v1/department-reports/{$report->id}/submit", ['manager_notes' => 'All good'])
        ->assertOk()->assertJsonPath('status', 'submitted')->assertJsonPath('manager_notes', 'All good');

    expect($departmentCycle->refresh()->completed_at)->not->toBeNull()
        ->and($departmentCycle->report_submitted_at)->not->toBeNull();
});

it('reminds incomplete departments once per working day, and the employee once 2 working days after submission', function () {
    $cycle = drOpen();
    $remind = app(SendCycleReminders::class);

    expect($remind->handle(CarbonImmutable::parse('2026-12-01 09:00'))['departments'])->toBe(1)
        ->and($remind->handle(CarbonImmutable::parse('2026-12-01 09:00'))['departments'])->toBe(0)
        ->and($remind->handle(CarbonImmutable::parse('2026-12-04 09:00'))['departments'])->toBe(0)  // Friday
        ->and($remind->handle(CarbonImmutable::parse('2026-12-02 09:00'))['departments'])->toBe(1);
    Event::assertDispatchedTimes(DepartmentReminderDue::class, 2);

    // An evaluation submitted on Dec 2 (simulated) and not acknowledged: reminder on WD+2 = Sat 5, only once.
    $evaluation = EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->firstOrFail();
    $evaluation->forceFill(['status' => EvaluationStatus::Submitted, 'submitted_at' => '2026-12-02 12:00:00'])->save();

    expect($remind->handle(CarbonImmutable::parse('2026-12-03 09:00'))['acknowledgments'])->toBe(0)
        ->and($remind->handle(CarbonImmutable::parse('2026-12-05 09:00'))['acknowledgments'])->toBe(1)
        ->and($remind->handle(CarbonImmutable::parse('2026-12-06 09:00'))['acknowledgments'])->toBe(0);
    Event::assertDispatched(EvaluationAcknowledgmentDue::class, fn ($e) => $e->evaluationId === $evaluation->id);
});

it('escalates once on day 4, flags Late, and keeps the flag after a late completion', function () {
    $cycle = drOpen();
    $escalate = app(EscalateLateDepartments::class);

    expect($escalate->handle(CarbonImmutable::parse('2026-12-03 09:30')))->toBe(0);

    $this->travelTo('2026-12-05 09:30:00');
    expect($escalate->handle(CarbonImmutable::now()))->toBe(1)
        ->and($escalate->handle(CarbonImmutable::now()))->toBe(0);

    $departmentCycle = DepartmentCycle::query()->where('cycle_id', $cycle->id)->sole();
    expect($departmentCycle->is_late)->toBeTrue();
    Event::assertDispatchedTimes(DepartmentsEscalated::class, 1);
    Event::assertDispatched(DepartmentsEscalated::class, fn ($e) => $e->lateDepartmentCycleIds === [$departmentCycle->id]);

    drFinishEvaluations($this->s['manager'], $this->s['managerUser']);
    $report = DepartmentReport::query()->where('cycle_id', $cycle->id)->sole();
    $this->actingAs($this->s['managerUser'])->postJson("/api/v1/department-reports/{$report->id}/submit")->assertOk();

    expect($departmentCycle->refresh()->completed_at)->not->toBeNull()
        ->and($departmentCycle->is_late)->toBeTrue();

    // Complete departments get no more reminders.
    expect(app(SendCycleReminders::class)->handle(CarbonImmutable::parse('2026-12-06 09:00'))['departments'])->toBe(0);
});

it('does not escalate a department that completed in time', function () {
    $cycle = drOpen();
    drFinishEvaluations($this->s['manager'], $this->s['managerUser']);
    $report = DepartmentReport::query()->where('cycle_id', $cycle->id)->sole();
    $this->actingAs($this->s['managerUser'])->postJson("/api/v1/department-reports/{$report->id}/submit")->assertOk();

    expect(app(EscalateLateDepartments::class)->handle(CarbonImmutable::parse('2026-12-05 09:30')))->toBe(1)
        ->and(DepartmentCycle::query()->sole()->is_late)->toBeFalse();
});

it('triggers the year-end summaries daily once last year\'s December cycle is open', function () {
    $trigger = app(TriggerYearEndSummaries::class);
    expect($trigger->handle(CarbonImmutable::parse('2027-01-02')))->toBeNull();

    PerformanceCycle::query()->create(['year' => 2026, 'month' => 12, 'deadline_on' => '2027-01-04', 'escalation_on' => '2027-01-05']);
    expect($trigger->handle(CarbonImmutable::parse('2027-01-02')))->toBeNull(); // created by the month-end alert, not open

    PerformanceCycle::query()->where('month', 12)->update(['opened_at' => '2027-01-01 00:30:00']);
    expect($trigger->handle(CarbonImmutable::parse('2027-01-02')))->toBeInt();
});

it('catches up a missed month-end alert once, up to the next working day', function () {
    // July 2026: Thu 30 is the last working day (Fri 31 weekend); the next working day is Sat Aug 1.
    $alert = app(SendMonthEndAlert::class);

    expect($alert->handle(CarbonImmutable::parse('2026-07-29 12:00')))->toBe(0)
        ->and($alert->handle(CarbonImmutable::parse('2026-08-01 08:00')))->toBe(1)   // caught up (July)
        ->and($alert->handle(CarbonImmutable::parse('2026-08-01 08:15')))->toBe(0);  // once

    // August's alert missed on its last working day (Mon 31) and on the next working day (Tue Sep 1): too late on Sep 2.
    expect($alert->handle(CarbonImmutable::parse('2026-09-02 10:00')))->toBe(0)
        ->and(PerformanceCycle::query()->where(['year' => 2026, 'month' => 8])->exists())->toBeFalse();
});

it('sends ONE combined daily reminder to a manager of two incomplete departments', function () {
    $second = Department::factory()->create();
    makeDepartmentManager($this->s['manager'], $second);
    Employee::factory()->inDepartment($second)->create(['hire_date' => '2020-01-01']);
    $cycle = drOpen();

    expect(DepartmentCycle::query()->where('cycle_id', $cycle->id)->count())->toBe(2)
        ->and(app(SendCycleReminders::class)->handle(CarbonImmutable::parse('2026-12-01 09:00'))['departments'])->toBe(2);

    Event::assertDispatchedTimes(DepartmentReminderDue::class, 1);
    Event::assertDispatched(DepartmentReminderDue::class, fn (DepartmentReminderDue $e) => $e->managerEmployeeId === $this->s['manager']->id
        && count($e->departmentCycleIds) === 2 && $e->cycleId === $cycle->id);
});

it('recomputes the deadline and escalation day when the cycle opens', function () {
    $this->travelTo('2026-11-30 10:00:00');
    app(SendMonthEndAlert::class)->handle(CarbonImmutable::now());
    app(Settings::class)->set('performance_deadline_working_days', 2);

    $cycle = drOpen();

    expect($cycle->refresh()->deadline_on->toDateString())->toBe('2026-12-02')
        ->and($cycle->escalation_on->toDateString())->toBe('2026-12-03');
});

it('recompiles incomplete departments\' draft reports with the daily reminder; submitting recompiles once more', function () {
    $cycle = drOpen();
    $report = DepartmentReport::query()->where('cycle_id', $cycle->id)->sole();
    expect($report->compiled_at?->toIso8601String())->toBe('2026-12-01T00:30:00+03:00');

    $this->travelTo('2026-12-01 09:00:00');
    app(SendCycleReminders::class)->handle(CarbonImmutable::now());
    expect($report->refresh()->compiled_at?->toIso8601String())->toBe('2026-12-01T09:00:00+03:00');

    $this->travelTo('2026-12-01 11:00:00');
    $this->actingAs($this->s['managerUser'])->postJson("/api/v1/department-reports/{$report->id}/submit")->assertOk()
        ->assertJsonPath('compiled_at', '2026-12-01T11:00:00+03:00');

    $this->travelTo('2026-12-02 09:00:00');
    app(SendCycleReminders::class)->handle(CarbonImmutable::now());
    expect($report->refresh()->compiled_at?->toIso8601String())->toBe('2026-12-01T11:00:00+03:00'); // frozen
});

it('runs the reminders and the escalation from their configurable times (V14)', function () {
    $settings = app(Settings::class);
    drOpen();

    expect(app(SendCycleReminders::class)->handle(CarbonImmutable::parse('2026-12-01 08:59'))['departments'])->toBe(0);
    $settings->set('performance_reminder_time', '08:30');
    expect(app(SendCycleReminders::class)->handle(CarbonImmutable::parse('2026-12-01 08:45'))['departments'])->toBe(1);

    // Escalation day Sat 5: not before 09:30; then an earlier setting; a missed day is caught up any time.
    expect(app(EscalateLateDepartments::class)->handle(CarbonImmutable::parse('2026-12-05 09:29')))->toBe(0);
    $settings->set('performance_escalation_time', '09:00');
    expect(app(EscalateLateDepartments::class)->handle(CarbonImmutable::parse('2026-12-05 09:10')))->toBe(1);
});

it('catches up a missed escalation day at any time on a later day', function () {
    drOpen();
    expect(app(EscalateLateDepartments::class)->handle(CarbonImmutable::parse('2026-12-06 00:15')))->toBe(1);
});

it('uses the acknowledgment-reminder setting (working days)', function () {
    $cycle = drOpen();
    app(Settings::class)->set('performance_acknowledgment_reminder_working_days', 3);
    $evaluation = EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->firstOrFail();
    $evaluation->forceFill(['status' => EvaluationStatus::Submitted, 'submitted_at' => '2026-12-02 12:00:00'])->save();

    // Dec 2 + 3 working days = Sun 6 (Fri 4 is the weekend).
    expect(app(SendCycleReminders::class)->handle(CarbonImmutable::parse('2026-12-05 09:00'))['acknowledgments'])->toBe(0)
        ->and(app(SendCycleReminders::class)->handle(CarbonImmutable::parse('2026-12-06 09:00'))['acknowledgments'])->toBe(1);
});

it('counts the month-end forms like Performance will: sub-department managers in, hired after the 15th out', function () {
    $sub = Department::factory()->create(['parent_id' => $this->s['department']->id]);
    $subManager = Employee::factory()->inDepartment($sub)->create(['hire_date' => '2020-01-01']);
    makeDepartmentManager($subManager, $sub);
    Employee::factory()->inDepartment($sub)->create(['hire_date' => '2020-01-01']);          // the sub-manager's
    Employee::factory()->inDepartment($this->s['department'])->create(['hire_date' => '2026-11-16']); // too late
    Employee::factory()->inDepartment($this->s['department'])->create(['hire_date' => '2026-11-15']); // in

    $this->travelTo('2026-11-30 10:00:00');
    app(SendMonthEndAlert::class)->handle(CarbonImmutable::now());

    // The top manager: the original employee + the sub-department manager + the one hired on the 15th = 3.
    Event::assertDispatched(MonthEndAlertDue::class, fn (MonthEndAlertDue $e) => $e->managerEmployeeId === $this->s['manager']->id && $e->evaluationsToDo === 3);
    Event::assertDispatched(MonthEndAlertDue::class, fn (MonthEndAlertDue $e) => $e->managerEmployeeId === $subManager->id && $e->evaluationsToDo === 1);
});
