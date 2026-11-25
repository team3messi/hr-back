<?php

declare(strict_types=1);

use Modules\Performance\Actions\OpenEvaluationForms;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Tests\Feature\Performance\Support\PerfWorld;

beforeEach(function () {
    $this->travelTo('2026-12-01 00:30:00');
    $this->w = PerfWorld::build();
});

it('opens one draft form per eligible employee, freezes the criteria and is idempotent', function () {
    $cycle = PerfWorld::cycle();

    $first = app(OpenEvaluationForms::class)->handle($cycle);
    $second = app(OpenEvaluationForms::class)->handle($cycle);

    expect($first['created'])->toBe(6)->and($first['skipped'])->toBe(0) // 7 employees in the fixture, minus the CEO
        ->and($second)->toBe(['created' => 0, 'skipped' => 6])
        ->and($cycle->refresh()->criteria_snapshot)->toHaveCount(5)
        ->and($cycle->opened_at)->not->toBeNull()
        ->and(EmployeeEvaluation::query()->where('status', EvaluationStatus::Draft)->count())->toBe(6);
});

it('gives the CEO and the Deputy CEO no monthly form (owner, 2026-11-24); a form opened before stays', function () {
    $deputy = $this->w->auditor; // the fixture's Deputy CEO, now hired in time
    PerfWorld::employee($deputy)->update(['hire_date' => '2025-01-01']);
    $cycle = PerfWorld::cycle();
    $earlier = EmployeeEvaluation::query()->create([
        'cycle_id' => $cycle->id, 'employee_id' => $this->w->ceo->employee_id, 'department_id' => $this->w->gm->id,
        'evaluator_employee_id' => null, 'evaluated_by_administration' => true, 'status' => EvaluationStatus::Draft,
    ]);

    app(OpenEvaluationForms::class)->handle($cycle);
    $ids = EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->pluck('employee_id')->all();

    expect($ids)->not->toContain($deputy->employee_id)
        ->toContain($this->w->alice->employee_id)
        ->and(EmployeeEvaluation::query()->whereKey($earlier->id)->exists())->toBeTrue() // existing forms untouched
        ->and(array_count_values($ids)[$this->w->ceo->employee_id])->toBe(1);
});

it('applies the hire-date and termination rules (M2)', function () {
    $lateHire = PerfWorld::user($this->w->it, employee: ['hire_date' => '2026-11-16']);
    $onTheFifteenth = PerfWorld::user($this->w->it, employee: ['hire_date' => '2026-11-15']);
    $leftDuring = PerfWorld::user($this->w->it, employee: ['status' => 'terminated', 'terminated_at' => '2026-11-30']);
    $leftAfter = PerfWorld::user($this->w->it, employee: ['status' => 'terminated', 'terminated_at' => '2026-12-01']);

    $cycle = PerfWorld::open();
    $ids = EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->pluck('employee_id')->all();

    expect($ids)->toContain($onTheFifteenth->employee_id, $leftAfter->employee_id)
        ->not->toContain($lateHire->employee_id, $leftDuring->employee_id);
});

it('assigns the evaluator: department manager, parent manager for managers, Administration at the top', function () {
    $cycle = PerfWorld::open();
    $evaluatorOf = fn ($user) => PerfWorld::formOf($user, $cycle);

    expect($evaluatorOf($this->w->alice)->evaluator_employee_id)->toBe($this->w->itManager->employee_id)
        ->and($evaluatorOf($this->w->itManager)->evaluator_employee_id)->toBe($this->w->gmManager->employee_id)
        ->and($evaluatorOf($this->w->gmManager)->evaluated_by_administration)->toBeTrue()
        ->and($evaluatorOf($this->w->gmManager)->evaluator_employee_id)->toBeNull()
        ->and($evaluatorOf($this->w->carol)->evaluated_by_administration)->toBeTrue() // OPS has no manager anywhere up
        ->and($evaluatorOf($this->w->alice)->department_id)->toBe($this->w->it->id);
});

it('walks up when the department has no manager', function () {
    $this->w->it->update(['manager_employee_id' => null]);

    expect(PerfWorld::formOf($this->w->alice, PerfWorld::open())->evaluator_employee_id)->toBe($this->w->gmManager->employee_id);
});
