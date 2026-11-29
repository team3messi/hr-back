<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\Performance\Actions\ExcludeEvaluation;
use Modules\Performance\Actions\GenerateYearEndSummaries;
use Modules\Performance\Actions\ReopenEvaluation;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Contracts\EvaluationProgress;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\AnnualEvaluationSummary;
use Modules\Performance\Services\YearFreeze;
use Tests\Feature\Performance\Support\PerfWorld;

beforeEach(function () {
    $this->travelTo('2026-12-01 09:00:00');
    $this->w = PerfWorld::build();
});

function gradeAndSubmit($world, $cycle, $user, $evaluator, Grade|array $grades): void
{
    $form = PerfWorld::formOf($user, $cycle);
    $map = is_array($grades) ? $grades : PerfWorld::grades($cycle, $grades);
    app(SaveEvaluationScores::class)->handle($form, $evaluator, $map);
    app(SubmitEvaluation::class)->handle($form, $evaluator);
}

it('reports progress per department, evaluator and Administration', function () {
    $cycle = PerfWorld::open();
    gradeAndSubmit($this->w, $cycle, $this->w->alice, $this->w->itManager, Grade::Good);

    $p = app(EvaluationProgress::class);
    $it = $p->forDepartment($cycle->id, $this->w->it->id);
    $admin = $p->forAdministration($cycle->id);

    expect([$it->total, $it->submitted, $it->remaining()])->toBe([3, 1, 2]) // itManager, alice, bob are IT members
        ->and($p->forEvaluator($cycle->id, $this->w->itManager->employee_id)->remaining())->toBe(1)
        ->and($admin->total)->toBe(3) // gmManager + carol + hr (OPS has no manager)
        ->and($p->departmentsWithForms($cycle->id))->toEqualCanonicalizing([$this->w->gm->id, $this->w->it->id, $this->w->ops->id])
        ->and($p->evaluatorsWithForms($cycle->id))->toEqualCanonicalizing([$this->w->itManager->employee_id, $this->w->gmManager->employee_id]);
});

it('summarizes the year per criterion (rounded .5 up), ignores excluded forms and freezes after December', function () {
    $oct = PerfWorld::open(PerfWorld::cycle(2026, 10));
    $nov = PerfWorld::open(PerfWorld::cycle(2026, 11));
    [$c1] = $oct->criterionIds();

    gradeAndSubmit($this->w, $oct, $this->w->alice, $this->w->itManager, [...PerfWorld::grades($oct, Grade::Good), $c1 => Grade::Excellent]);
    gradeAndSubmit($this->w, $nov, $this->w->alice, $this->w->itManager, PerfWorld::grades($nov, Grade::Good));
    app(ExcludeEvaluation::class)->handle(PerfWorld::formOf($this->w->bob, $nov), $this->w->itManager, 'Leave');

    expect(app(GenerateYearEndSummaries::class)->handle(2026))->toBe(1);

    $summary = AnnualEvaluationSummary::query()->where('employee_id', $this->w->alice->employee_id)->sole();
    $first = collect($summary->criteria_averages)->firstWhere('criterion_id', $c1);

    expect($summary->months_evaluated)->toBe(2)
        ->and($first['average'])->toEqual(8.0)->and($first['grade'])->toBe(8)   // (10 + 6) / 2
        ->and((float) $summary->overall_average)->toBe(6.4)->and($summary->overall_grade)->toBe(6)
        ->and($summary->locked_at)->toBeNull()
        ->and(AnnualEvaluationSummary::query()->where('employee_id', $this->w->bob->employee_id)->exists())->toBeFalse();

    $dec = PerfWorld::cycle(2026, 12);
    $this->travelTo('2027-01-06 09:00:00'); // December not complete, before 31 Jan: still open
    app(GenerateYearEndSummaries::class)->handle(2026);
    expect($summary->refresh()->locked_at)->toBeNull();

    DepartmentCycle::query()->create(['cycle_id' => $dec->id, 'department_id' => $this->w->it->id, 'completed_at' => now()]);
    app(GenerateYearEndSummaries::class)->handle(2026);
    expect($summary->refresh()->locked_at)->not->toBeNull()
        ->and(app(GenerateYearEndSummaries::class)->handle(2026))->toBe(0);
});

it('shows the year summary to the employee, their managers and Admin/HR only', function () {
    $nov = PerfWorld::open();
    gradeAndSubmit($this->w, $nov, $this->w->alice, $this->w->itManager, Grade::Excellent);
    app(GenerateYearEndSummaries::class)->handle(2026);
    $uri = "/api/v1/employees/{$this->w->alice->employee_id}/evaluations/summary?year=2026";

    foreach (['alice' => 200, 'gmManager' => 200, 'hr' => 200, 'bob' => 404, 'ceo' => 404] as $who => $status) {
        Sanctum::actingAs($this->w->{$who});
        $this->getJson($uri)->assertStatus($status);
    }

    Sanctum::actingAs($this->w->alice);
    $this->getJson($uri)->assertJsonPath('data.overall_grade', 10)->assertJsonPath('data.overall_grade_label', 'Excellent');
});

it('flags an evaluator who gave 3+ employees identical grades, without any grade distribution (performance.monitor, G-13)', function () {
    $nov = PerfWorld::open();
    $third = PerfWorld::user($this->w->it);
    $nov = PerfWorld::open($nov); // picks up the new employee (idempotent)

    foreach ([$this->w->alice, $this->w->bob, $third] as $user) {
        gradeAndSubmit($this->w, $nov, $user, $this->w->itManager, Grade::Good);
    }

    Sanctum::actingAs($this->w->auditor);
    $data = $this->getJson('/api/v1/performance/consistency?year=2026&month=11')->assertOk()->json('data');

    $it = collect($data['evaluators'])->firstWhere('evaluator.id', $this->w->itManager->employee_id);
    expect($it['uniform_grades'])->toBeTrue()
        ->and($it['done'])->toBe(3)
        ->and($it)->not->toHaveKey('grade_distribution')->not->toHaveKey('uniform_months')
        ->and(array_keys($it))->toEqualCanonicalizing(['evaluator', 'forms', 'done', 'completion_rate', 'uniform_grades'])
        ->and(collect($data['departments'])->firstWhere('department.id', $this->w->it->id)['forms'])->toBe(4);

    Sanctum::actingAs($this->w->itManager);
    $this->getJson('/api/v1/performance/consistency?year=2026')->assertForbidden();
});

it('lists criteria to everyone and lets only Administration change them', function () {
    Sanctum::actingAs($this->w->alice);
    $this->getJson('/api/v1/evaluation-criteria')->assertOk()->assertJsonCount(5, 'data');
    $this->postJson('/api/v1/evaluation-criteria', [])->assertForbidden();

    Sanctum::actingAs($this->w->admin);
    $id = $this->postJson('/api/v1/evaluation-criteria', ['code' => 'punctuality', 'name_ar' => 'الانضباط', 'position' => 9])
        ->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/evaluation-criteria/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    $this->postJson('/api/v1/evaluation-criteria', ['code' => 'punctuality', 'name_ar' => 'x'])->assertUnprocessable();
});

it('answers a new criterion with its stored defaults (is_active true when omitted)', function () {
    Sanctum::actingAs($this->w->admin);

    $this->postJson('/api/v1/evaluation-criteria', ['code' => 'teamwork_x', 'name_ar' => 'العمل الجماعي', 'position' => 10])
        ->assertCreated()
        ->assertJsonPath('data.is_active', true);
});

it('never returns a grade distribution, and flags uniform grades only once the evaluator is finished', function () {
    $nov = PerfWorld::open();
    $third = PerfWorld::user($this->w->it);
    $nov = PerfWorld::open($nov);

    app(SaveEvaluationScores::class)->handle(PerfWorld::formOf($this->w->gmManager, $nov), $this->w->admin, PerfWorld::grades($nov, Grade::Weak));
    app(SubmitEvaluation::class)->handle(PerfWorld::formOf($this->w->gmManager, $nov), $this->w->admin);

    foreach ([$this->w->alice, $this->w->bob, $third] as $user) {
        gradeAndSubmit($this->w, $nov, $user, $this->w->itManager, Grade::Good);
    }

    $reopened = PerfWorld::formOf($third, $nov);
    app(ReopenEvaluation::class)->handle($reopened, $this->w->admin, 'Recheck');

    Sanctum::actingAs($this->w->auditor);
    $data = $this->getJson('/api/v1/performance/consistency?year=2026&month=11')->assertOk()->json('data');
    $evaluators = collect($data['evaluators']);

    expect($evaluators->firstWhere('evaluator.type', 'administration'))->not->toHaveKey('grade_distribution')
        ->and($evaluators->firstWhere('evaluator.type', 'administration')['uniform_grades'])->toBeFalse() // 1 graded form
        ->and($evaluators->firstWhere('evaluator.id', $this->w->itManager->employee_id)['uniform_grades'])->toBeFalse(); // a draft is left
});

it('answers 404 to a stranger before validating the year, and drops a stale unfrozen summary', function () {
    $nov = PerfWorld::open();
    gradeAndSubmit($this->w, $nov, $this->w->alice, $this->w->itManager, Grade::Good);
    app(GenerateYearEndSummaries::class)->handle(2026);

    Sanctum::actingAs($this->w->bob);
    $this->getJson("/api/v1/employees/{$this->w->alice->employee_id}/evaluations/summary?year=abc")->assertNotFound();

    app(ReopenEvaluation::class)->handle(PerfWorld::formOf($this->w->alice, $nov), $this->w->admin, 'Recheck');
    app(GenerateYearEndSummaries::class)->handle(2026);

    expect(AnnualEvaluationSummary::query()->where('employee_id', $this->w->alice->employee_id)->exists())->toBeFalse();
});

it('computes the overall average and grade across criteria and months', function () {
    $months = [];
    foreach ([1, 2, 3] as $m) {
        $months[$m] = PerfWorld::open(PerfWorld::cycle(2026, $m));
    }
    [$c1, $c2, $c3, $c4, $c5] = $months[1]->criterionIds();
    // c1..c3: 6,4,4 → 4.67; c4..c5: 6,6,4 → 5.33 → overall 4.93 → grade 5.
    foreach ($months as $m => $cycle) {
        $g = fn (int $first, int $rest) => $m === 1 ? Grade::from($first) : Grade::from($rest);
        gradeAndSubmit($this->w, $cycle, $this->w->alice, $this->w->itManager, [
            $c1 => $g(6, 4), $c2 => $g(6, 4), $c3 => $g(6, 4), $c4 => $m === 3 ? Grade::Acceptable : Grade::Good, $c5 => $m === 3 ? Grade::Acceptable : Grade::Good,
        ]);
    }

    app(GenerateYearEndSummaries::class)->handle(2026);
    $summary = AnnualEvaluationSummary::query()->where('employee_id', $this->w->alice->employee_id)->sole();

    expect($summary->overall_average)->toBe('4.93')->and($summary->overall_grade)->toBe(5);
});

it('freezes on 31 January at the latest even when December is incomplete', function () {
    $nov = PerfWorld::open();
    gradeAndSubmit($this->w, $nov, $this->w->alice, $this->w->itManager, Grade::Good);
    $dec = PerfWorld::cycle(2026, 12);
    DepartmentCycle::query()->create(['cycle_id' => $dec->id, 'department_id' => $this->w->it->id, 'completed_at' => now()]);
    DepartmentCycle::query()->create(['cycle_id' => $dec->id, 'department_id' => $this->w->ops->id, 'completed_at' => null]);

    $this->travelTo('2027-01-30 09:00:00');
    expect(app(YearFreeze::class)->isFrozen(2026))->toBeFalse();

    $this->travelTo('2027-01-31 09:00:00');
    app(GenerateYearEndSummaries::class)->handle(2026);

    expect(AnnualEvaluationSummary::query()->where('employee_id', $this->w->alice->employee_id)->sole()->locked_at)->not->toBeNull();
});
