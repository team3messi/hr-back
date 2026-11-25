<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;
use Modules\DepartmentReports\Events\DepartmentReminderDue;
use Modules\DepartmentReports\Events\DepartmentsEscalated;
use Modules\DepartmentReports\Events\EvaluationAcknowledgmentDue;
use Modules\DepartmentReports\Events\MonthEndAlertDue;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\Employees\Models\Employee;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\PerformanceCycle;

require_once __DIR__.'/DepartmentReportsHelpers.php';

/*
| A fresh install: the night run opens last month's cycle before HR imports the employees (go-live). That empty cycle
| must not stay empty: the next run opens it again with the forms; once it has forms it is never reopened.
*/

beforeEach(function () {
    Event::fake([MonthEndAlertDue::class, DepartmentReminderDue::class, DepartmentsEscalated::class, EvaluationAcknowledgmentDue::class]);
    $this->s = drSetup();
});

it('opens a cycle that was opened without any form again once employees exist, then never again', function () {
    // Before the import: nobody qualifies for November (hired after the 15th).
    Employee::query()->update(['hire_date' => '2026-11-20']);
    $this->travelTo('2026-12-01 00:30:00');
    $first = app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());

    expect($first)->not->toBeNull()
        ->and(EmployeeEvaluation::query()->count())->toBe(0);
    $openedAt = $first->fresh()?->opened_at?->toIso8601String();

    // The go-live import brings the real hire dates; the next night run fills the cycle.
    Employee::query()->update(['hire_date' => '2020-01-01']);
    $this->travelTo('2026-12-02 00:30:00');
    $second = app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());

    $cycle = PerformanceCycle::query()->where(['year' => 2026, 'month' => 11])->sole();
    expect($second?->id)->toBe($cycle->id)
        ->and(EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->where('employee_id', $this->s['employee']->id)->exists())->toBeTrue()
        ->and(DepartmentCycle::query()->where('cycle_id', $cycle->id)->where('department_id', $this->s['department']->id)->exists())->toBeTrue()
        ->and($cycle->opened_at->toIso8601String())->toBe($openedAt); // the original opening time stays

    // With forms, it is never reopened.
    $forms = EmployeeEvaluation::query()->count();
    $this->travelTo('2026-12-03 00:30:00');
    expect(app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now()))->toBeNull()
        ->and(EmployeeEvaluation::query()->count())->toBe($forms);
});
