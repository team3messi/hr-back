<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Performance\Actions\OpenEvaluationForms;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\PerformanceCycle;
use Modules\Performance\Services\PerformanceFlags;
use Tests\Feature\Performance\Support\PerfWorld;

/*
| V55: besides the monthly form, weekly forms and forms for days the evaluator chooses. Only monthly forms count in
| summaries, indicators and the monthly opening.
*/

beforeEach(function () {
    $this->travelTo('2026-12-10 09:00:00');
    $this->w = PerfWorld::build();
});

function addPeriod(string $employeeId, array $data)
{
    return test()->postJson("/api/v1/employees/{$employeeId}/evaluations", $data);
}

it('adds the monthly form, several weekly ones and a custom one for the same employee', function () {
    Sanctum::actingAs($this->w->itManager);
    $id = $this->w->alice->employee_id;

    addPeriod($id, ['year' => 2026, 'month' => 12])->assertCreated()->assertJsonPath('data.period.type', 'monthly');
    addPeriod($id, ['period_type' => 'weekly', 'starts_on' => '2026-11-28'])->assertCreated()
        ->assertJsonPath('data.period', ['type' => 'weekly', 'starts_on' => '2026-11-28', 'ends_on' => '2026-12-04'])
        ->assertJsonPath('data.cycle.month', 11)
        ->assertJsonPath('data.attendance', null);
    addPeriod($id, ['period_type' => 'weekly', 'starts_on' => '2026-12-05'])->assertCreated();
    addPeriod($id, ['period_type' => 'custom', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-03'])->assertCreated()
        ->assertJsonPath('data.period.ends_on', '2026-12-03')
        ->assertJsonPath('data.abilities.scores', true);

    expect(EmployeeEvaluation::query()->where('employee_id', $id)->count())->toBe(4);
});

it('refuses the same period twice, a second monthly form, a future start and a bad range', function () {
    Sanctum::actingAs($this->w->hr);
    $id = $this->w->alice->employee_id;
    $week = ['period_type' => 'weekly', 'starts_on' => '2026-12-01'];

    addPeriod($id, $week)->assertCreated();
    addPeriod($id, $week)->assertUnprocessable()->assertJsonPath('errors.starts_on.0', __('performance.add_period_exists'));
    addPeriod($id, ['year' => 2026, 'month' => 12])->assertCreated();
    addPeriod($id, ['year' => 2026, 'month' => 12])->assertUnprocessable()->assertJsonValidationErrors('month');
    addPeriod($id, ['period_type' => 'weekly', 'starts_on' => '2026-12-11'])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    addPeriod($id, ['period_type' => 'custom', 'starts_on' => '2026-12-05', 'ends_on' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    addPeriod($id, ['period_type' => 'custom', 'starts_on' => '2026-06-01', 'ends_on' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    addPeriod($id, ['period_type' => 'custom', 'starts_on' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
});

it('submits a weekly form without attendance totals, and it does not count in the indicator', function () {
    Sanctum::actingAs($this->w->itManager);
    $employee = $this->w->alice->employee_id;
    $form = addPeriod($employee, ['period_type' => 'weekly', 'starts_on' => '2026-12-01'])->assertCreated()->json('data.id');
    $criteria = PerformanceCycle::query()->where(['year' => 2026, 'month' => 12])->sole()->criterionIds();

    $this->putJson("/api/v1/evaluations/{$form}/scores", ['scores' => array_map(fn (string $c) => ['criterion_id' => $c, 'grade' => 2, 'justification' => 'ضعيف'], $criteria)])->assertOk();
    $this->postJson("/api/v1/evaluations/{$form}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');

    expect(EmployeeEvaluation::query()->findOrFail($form)->attendance_snapshot)->toBeNull()
        ->and(app(PerformanceFlags::class)->compute([$employee]))->toBe([]);
});

it('does not stop the monthly opening from creating the monthly form', function () {
    Sanctum::actingAs($this->w->itManager);
    $employee = $this->w->alice->employee_id;
    addPeriod($employee, ['period_type' => 'weekly', 'starts_on' => '2026-12-01'])->assertCreated();

    app(OpenEvaluationForms::class)->handle(PerformanceCycle::query()->where(['year' => 2026, 'month' => 12])->sole());

    expect(EmployeeEvaluation::query()->monthly()->where('employee_id', $employee)->count())->toBe(1);
});

it('lets HR fill and submit a draft whose evaluator is the department manager (V56), never HR\'s own form', function () {
    Sanctum::actingAs($this->w->itManager);
    $id = addPeriod($this->w->alice->employee_id, ['year' => 2026, 'month' => 12])->assertCreated()->json('data.id');
    $criteria = PerformanceCycle::query()->where(['year' => 2026, 'month' => 12])->sole()->criterionIds();

    Sanctum::actingAs($this->w->hr);
    $this->getJson("/api/v1/evaluations/{$id}")->assertOk()->assertJsonPath('data.abilities.scores', true);
    $this->putJson("/api/v1/evaluations/{$id}/scores", ['scores' => array_map(fn (string $c) => ['criterion_id' => $c, 'grade' => 8], $criteria)])->assertOk();
    $this->postJson("/api/v1/evaluations/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');

    $form = EmployeeEvaluation::query()->findOrFail($id);
    expect($form->evaluator_employee_id)->toBe($this->w->itManager->employee_id)
        ->and($form->submitted_by_user_id)->toBe($this->w->hr->id);

    if ($this->w->hr->employee_id !== null) {
        $own = EmployeeEvaluation::factory()->create(['employee_id' => $this->w->hr->employee_id, 'cycle_id' => $form->cycle_id]);
        expect($this->putJson("/api/v1/evaluations/{$own->id}/scores", ['scores' => [['criterion_id' => $criteria[0], 'grade' => 8]]])->status())->toBeIn([403, 404]);
    }
});
