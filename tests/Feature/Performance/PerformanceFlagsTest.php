<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\PerformanceCycle;
use Modules\Performance\Services\PerformanceFlags;
use Tests\Feature\Performance\Support\PerfWorld;

require_once __DIR__.'/Support/PerfWorld.php';

/*
| V46: the evaluation grades are out of 10; an employee whose latest evaluated month averages 7 or less carries the
| `low` indicator, and the `repeated` one when the month right before was also 7 or less. Seen by HR and the employee's
| managers only, never by the employee.
*/

beforeEach(function () {
    $this->travelTo('2026-12-05 09:00:00');
    $this->w = PerfWorld::build();
});

/** Opens the month's forms and grades (and submits) one employee's form with the same grade on every criterion. */
function pfMonth(object $w, int $month, int $grade, ?object $user = null): void
{
    $cycle = PerfWorld::open(PerfWorld::cycle(2026, $month));
    $form = PerfWorld::formOf($user ?? $w->alice, $cycle);
    app(SaveEvaluationScores::class)->handle($form, $w->itManager, PerfWorld::grades($cycle, Grade::from($grade)));
    app(SubmitEvaluation::class)->handle($form, $w->itManager);
}

it('marks one low month `low`', function () {
    $alice = $this->w->alice->employee_id;
    pfMonth($this->w, 10, 9);
    pfMonth($this->w, 11, 7);

    $flag = app(PerformanceFlags::class)->compute([$alice])[$alice];
    expect($flag['level'])->toBe('low')->and($flag['latest_average'])->toBe(7.0);
});

it('marks two consecutive low months `repeated`', function () {
    $alice = $this->w->alice->employee_id;
    pfMonth($this->w, 11, 7);
    pfMonth($this->w, 12, 5);

    $flag = app(PerformanceFlags::class)->compute([$alice])[$alice];
    expect($flag['level'])->toBe('repeated')->and($flag['latest_average'])->toBe(5.0)
        ->and(array_column($flag['months'], 'month'))->toBe([12, 11]);
});

it('does not repeat across a gap, nor when the month before was fine, nor for old months', function () {
    $alice = $this->w->alice->employee_id;

    // October low, November missing, December low: not consecutive.
    pfMonth($this->w, 10, 6);
    pfMonth($this->w, 12, 6);
    expect(app(PerformanceFlags::class)->compute([$alice])[$alice]['level'])->toBe('low');
});

it('is empty when the latest month is fine, even if an older one was low', function () {
    $alice = $this->w->alice->employee_id;
    pfMonth($this->w, 11, 4);
    pfMonth($this->w, 12, 9);

    expect(app(PerformanceFlags::class)->compute([$alice]))->toBe([]);
});

it('ignores a low month older than the last three months', function () {
    $alice = $this->w->alice->employee_id;
    pfMonth($this->w, 7, 3);

    expect(app(PerformanceFlags::class)->compute([$alice]))->toBe([]);
});

it('shows the indicator on the employee to HR and the manager, never to the employee', function () {
    $alice = $this->w->alice->employee_id;
    pfMonth($this->w, 11, 7);
    pfMonth($this->w, 12, 6);
    $uri = "/api/v1/employees/{$alice}";

    foreach (['hr', 'itManager'] as $who) {
        Sanctum::actingAs($this->w->{$who});
        $this->getJson($uri)->assertOk()->assertJsonPath('data.performance_flag.level', 'repeated')
            ->assertJsonPath('data.performance_flag.latest_average', 6);
    }

    Sanctum::actingAs($this->w->alice);
    $this->getJson($uri)->assertOk()->assertJsonMissingPath('data.performance_flag');

    // An unflagged employee of the same viewer: the key is there and null.
    Sanctum::actingAs($this->w->hr);
    $this->getJson("/api/v1/employees/{$this->w->bob->employee_id}")->assertOk()->assertJsonPath('data.performance_flag', null);
});

it('lists the indicators in the employee list, in one query for the page', function () {
    pfMonth($this->w, 12, 7);
    Sanctum::actingAs($this->w->hr);

    $rows = collect($this->getJson('/api/v1/employees?per_page=100')->assertOk()->json('data'));
    $alice = $rows->firstWhere('id', $this->w->alice->employee_id);
    expect($alice['performance_flag']['level'])->toBe('low')
        ->and($rows->firstWhere('id', $this->w->bob->employee_id)['performance_flag'])->toBeNull();
});

it('lists the flagged employees for HR and for the manager of their department only', function () {
    pfMonth($this->w, 11, 6);
    pfMonth($this->w, 12, 6);
    // Bob: only December, 6 of 10: low, not repeated.
    $december = PerformanceCycle::query()->where('year', 2026)->where('month', 12)->firstOrFail();
    $bobForm = PerfWorld::formOf($this->w->bob, $december);
    app(SaveEvaluationScores::class)->handle($bobForm, $this->w->itManager, PerfWorld::grades($december, Grade::Six));
    app(SubmitEvaluation::class)->handle($bobForm, $this->w->itManager);

    Sanctum::actingAs($this->w->hr);
    $all = $this->getJson('/api/v1/performance/flags')->assertOk();
    expect(collect($all->json('data'))->pluck('employee.id')->all())->toContain($this->w->alice->employee_id);
    expect($all->json('data.0.level'))->toBe('repeated'); // repeated first

    $this->getJson('/api/v1/performance/flags?level=repeated')->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.employee.id', $this->w->alice->employee_id)->assertJsonPath('data.0.months.1.month', 11);
    $this->getJson('/api/v1/performance/flags?level=low')->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.employee.id', $this->w->bob->employee_id);

    Sanctum::actingAs($this->w->itManager);
    $this->getJson('/api/v1/performance/flags')->assertOk()->assertJsonPath('meta.total', 2);

    // An employee, and a head of another department, see none.
    Sanctum::actingAs($this->w->alice);
    $this->getJson('/api/v1/performance/flags')->assertOk()->assertJsonPath('meta.total', 0);
});

it('takes grades out of 10 only', function () {
    $cycle = PerfWorld::open(PerfWorld::cycle(2026, 12));
    $form = PerfWorld::formOf($this->w->alice, $cycle);
    Sanctum::actingAs($this->w->itManager);

    $body = fn (int $g) => ['scores' => [['criterion_id' => $cycle->criterionIds()[0], 'grade' => $g]]];
    $this->putJson("/api/v1/evaluations/{$form->id}/scores", $body(10))->assertOk()->assertJsonPath('data.scores.0.grade', 10)
        ->assertJsonPath('data.scores.0.grade_label', 'Excellent');
    $this->putJson("/api/v1/evaluations/{$form->id}/scores", $body(7))->assertOk()->assertJsonPath('data.scores.0.grade_label', 'Very good');
    $this->putJson("/api/v1/evaluations/{$form->id}/scores", $body(11))->assertUnprocessable()->assertJsonValidationErrors('scores.0.grade');
    $this->putJson("/api/v1/evaluations/{$form->id}/scores", $body(0))->assertUnprocessable();
});
