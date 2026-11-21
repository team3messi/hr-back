<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\DepartmentReports\Actions\EscalateLateDepartments;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;
use Modules\DepartmentReports\Actions\SendCycleReminders;
use Modules\DepartmentReports\Actions\SendMonthEndAlert;
use Modules\DepartmentReports\Events\DepartmentReminderDue;
use Modules\DepartmentReports\Events\DepartmentsEscalated;
use Modules\DepartmentReports\Events\EvaluationAcknowledgmentDue;
use Modules\DepartmentReports\Events\MonthEndAlertDue;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\Listeners\SendPerformanceNotifications;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Events\EvaluationCommented;
use Modules\Performance\Events\EvaluationReopened;
use Modules\Performance\Events\EvaluationResponded;
use Modules\Performance\Events\EvaluationSubmitted;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\PerformanceCycle;

require_once __DIR__.'/DepartmentReportsHelpers.php';

beforeEach(function () {
    // Wiring owned by the lead (NotificationsServiceProvider); added here until it lands.
    $map = [
        MonthEndAlertDue::class => 'monthEnd', DepartmentReminderDue::class => 'reminder', DepartmentsEscalated::class => 'escalated',
        EvaluationAcknowledgmentDue::class => 'acknowledgmentDue', EvaluationSubmitted::class => 'submitted',
        EvaluationCommented::class => 'commented', EvaluationResponded::class => 'responded', EvaluationReopened::class => 'reopened',
    ];

    foreach ($map as $event => $method) {
        $listening = collect(Event::getRawListeners()[$event] ?? [])->contains(fn ($l) => is_array($l) && $l[0] === SendPerformanceNotifications::class);

        if (! $listening) {
            Event::listen($event, [SendPerformanceNotifications::class, $method]);
        }
    }

    $this->s = drSetup();
});

/** @return list<string> kinds of the user's in-app notifications */
function drKinds(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->pluck('type')->all();
}

it('notifies the manager at month end, reminds them, and escalates late departments to Administration', function () {
    $this->travelTo('2026-11-30 10:00:00');
    app(SendMonthEndAlert::class)->handle(CarbonImmutable::now());
    expect(drKinds($this->s['managerUser']))->toBe(['performance.month_end'])
        ->and($this->s['managerUser']->notifications()->sole()->data['body'])->toContain('2026-11')->toContain('2026-12-03');

    $this->travelTo('2026-12-01 00:30:00');
    app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());
    $this->travelTo('2026-12-01 09:00:00');
    app(SendCycleReminders::class)->handle(CarbonImmutable::now());
    $reminder = $this->s['managerUser']->notifications()->where('type', 'performance.reminder')->sole();
    expect($reminder->data['body'])->toContain($this->s['department']->name_ar)->toContain('2026-12-03');

    $this->travelTo('2026-12-05 09:30:00');
    app(EscalateLateDepartments::class)->handle(CarbonImmutable::now());
    $escalation = $this->s['admin']->notifications()->where('type', 'performance.escalated')->sole();
    expect($escalation->data['body'])->toContain($this->s['department']->name_ar)
        ->and(drKinds($this->s['user']))->toBe([]);
});

it('tells the employee on submission (not on exclusion), and routes objection, response and reopening, never with grades', function () {
    $this->travelTo('2026-12-01 00:30:00');
    $cycle = app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());
    $evaluation = EmployeeEvaluation::query()->where('cycle_id', $cycle?->id)->where('employee_id', $this->s['employee']->id)->sole();

    $evaluation->forceFill(['status' => EvaluationStatus::Excluded])->save();
    EvaluationSubmitted::dispatch($evaluation->id, $evaluation->cycle_id, $evaluation->department_id, $evaluation->evaluator_employee_id);
    expect(drKinds($this->s['user']))->toBe([]);

    $evaluation->forceFill(['status' => EvaluationStatus::Submitted, 'submitted_at' => now()])->save();
    EvaluationSubmitted::dispatch($evaluation->id, $evaluation->cycle_id, $evaluation->department_id, $evaluation->evaluator_employee_id);
    EvaluationAcknowledgmentDue::dispatch($evaluation->id);
    EvaluationCommented::dispatch($evaluation->id, false);
    EvaluationCommented::dispatch($evaluation->id, true);
    EvaluationResponded::dispatch($evaluation->id);
    EvaluationReopened::dispatch($evaluation->id, $evaluation->cycle_id, $evaluation->department_id, $evaluation->evaluator_employee_id);

    expect(drKinds($this->s['user']))->toBe(['performance.evaluation_submitted', 'performance.evaluation_acknowledgment_due', 'performance.evaluation_responded'])
        ->and(drKinds($this->s['hr']))->toBe(['performance.evaluation_objection'])
        ->and(drKinds($this->s['managerUser']))->toBe(['performance.evaluation_responded_evaluator', 'performance.evaluation_reopened'])
        ->and(drKinds($this->s['admin']))->toBe(['performance.evaluation_objection']); // HR too (Administration = HR, V1)

    foreach ([$this->s['user'], $this->s['hr'], $this->s['managerUser']] as $user) {
        foreach ($user->notifications as $notification) {
            expect(json_encode($notification->data))->not->toContain('grade')->not->toContain('score');
        }
    }
});

it('does not notify an inactive manager', function () {
    $this->s['managerUser']->forceFill(['is_active' => false])->save();
    $this->travelTo('2026-11-30 10:00:00');
    app(SendMonthEndAlert::class)->handle(CarbonImmutable::now());

    expect(drKinds($this->s['managerUser']))->toBe([])
        ->and(User::role(Role::Hr->value)->first()?->notifications()->count())->toBe(0);
});

it('tells HR when a department report is submitted, and links the month-end alert to the form list', function () {
    $this->travelTo('2026-11-30 10:00:00');
    app(SendMonthEndAlert::class)->handle(CarbonImmutable::now());
    $alert = $this->s['managerUser']->notifications()->where('type', 'performance.month_end')->sole();
    $cycleId = PerformanceCycle::query()->where(['year' => 2026, 'month' => 11])->value('id');
    expect($alert->data['url_path'])->toBe('/evaluations?cycle_id='.$cycleId);

    $this->travelTo('2026-12-01 00:30:00');
    app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());
    $report = DepartmentReport::query()->sole();
    $this->actingAs($this->s['managerUser'])->postJson("/api/v1/department-reports/{$report->id}/submit")->assertOk();

    foreach ([$this->s['hr'], $this->s['admin']] as $hr) {
        $notice = $hr->notifications()->where('type', 'performance.report_submitted')->sole();
        expect($notice->data['url_path'])->toBe("/department-reports/{$report->id}")
            ->and($notice->data['body'])->toContain($this->s['department']->name_ar);
    }
    expect(drKinds($this->s['user']))->not->toContain('performance.report_submitted');
});
