<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\PerformanceCycle;
use Tests\Feature\Performance\Support\PerfWorld;

/*
| V41: POST employees/{employee}/evaluations — HR or one of the employee's managers adds the employee's form for a
| month without waiting for the monthly opening.
*/

beforeEach(function () {
    $this->travelTo('2026-12-10 09:00:00');
    $this->w = PerfWorld::build();
});

function addEvaluation(string $employeeId, int $year = 2026, int $month = 12)
{
    return test()->postJson("/api/v1/employees/{$employeeId}/evaluations", ['year' => $year, 'month' => $month]);
}

it('lets the department manager add a form they evaluate themself', function () {
    Sanctum::actingAs($this->w->itManager);

    $id = addEvaluation($this->w->alice->employee_id)->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->json('data.id');

    $form = EmployeeEvaluation::query()->findOrFail($id);
    $cycle = PerformanceCycle::query()->where(['year' => 2026, 'month' => 12])->sole();

    expect($form->evaluator_employee_id)->toBe($this->w->itManager->employee_id)
        ->and($form->evaluated_by_administration)->toBeFalse()
        ->and($cycle->criteria_snapshot)->toHaveCount(5)
        ->and($cycle->opened_at)->toBeNull(); // the monthly opening still runs for everyone else

    $this->getJson("/api/v1/evaluations/{$id}")->assertOk()->assertJsonPath('data.abilities.scores', true);
});

it('lets HR add a form: the usual evaluator fills it, HR sees it', function () {
    Sanctum::actingAs($this->w->hr);

    $id = addEvaluation($this->w->alice->employee_id)->assertCreated()->json('data.id');

    expect(EmployeeEvaluation::query()->findOrFail($id)->evaluator_employee_id)->toBe($this->w->itManager->employee_id);

    Sanctum::actingAs($this->w->itManager);
    $this->getJson("/api/v1/evaluations/{$id}")->assertOk()->assertJsonPath('data.abilities.scores', true);
});

it('refuses a second form for the same month', function () {
    Sanctum::actingAs($this->w->hr);
    addEvaluation($this->w->alice->employee_id)->assertCreated();

    addEvaluation($this->w->alice->employee_id)->assertUnprocessable()
        ->assertJsonPath('errors.month.0', __('performance.add_already_exists'));
});

it('refuses a future month, the CEO and a hire after the month', function () {
    Sanctum::actingAs($this->w->hr);

    addEvaluation($this->w->alice->employee_id, 2027, 1)->assertUnprocessable()->assertJsonValidationErrors('month');
    addEvaluation($this->w->ceo->employee_id)->assertUnprocessable()->assertJsonPath('errors.employee.0', __('performance.add_executive'));

    $late = PerfWorld::user($this->w->it, employee: ['hire_date' => '2026-12-05']);
    addEvaluation($late->employee_id, 2026, 11)->assertUnprocessable()->assertJsonValidationErrors('employee');

    expect(EmployeeEvaluation::query()->count())->toBe(0);
});

it('is forbidden to a colleague and for oneself', function () {
    Sanctum::actingAs($this->w->bob);
    expect(addEvaluation($this->w->alice->employee_id)->status())->toBeIn([403, 404]);

    Sanctum::actingAs($this->w->itManager);
    expect(addEvaluation($this->w->itManager->employee_id)->status())->toBeIn([403, 404]);

    expect(EmployeeEvaluation::query()->count())->toBe(0);
});

it('validates the month', function () {
    Sanctum::actingAs($this->w->hr);

    $this->postJson("/api/v1/employees/{$this->w->alice->employee_id}/evaluations", ['year' => 2026, 'month' => 13])
        ->assertUnprocessable()->assertJsonValidationErrors('month');
});

it('V42: sends each form\'s average once submitted, null while a draft', function () {
    Sanctum::actingAs($this->w->itManager);
    $id = addEvaluation($this->w->alice->employee_id)->assertCreated()->assertJsonPath('data.average', null)->json('data.id');
    $criteria = PerformanceCycle::query()->where(['year' => 2026, 'month' => 12])->sole()->criterionIds();

    $grades = [5, 4, 4, 3, 5];
    $this->putJson("/api/v1/evaluations/{$id}/scores", ['scores' => array_map(
        fn (string $criterion, int $grade): array => ['criterion_id' => $criterion, 'grade' => $grade],
        $criteria,
        array_slice($grades, 0, count($criteria)),
    )])->assertOk()->assertJsonPath('data.average', null);
    $this->postJson("/api/v1/evaluations/{$id}/submit")->assertOk()->assertJsonPath('data.average', 4.2);

    $this->getJson("/api/v1/evaluations?scope=all&employee_id={$this->w->alice->employee_id}")
        ->assertOk()->assertJsonPath('data.0.average', 4.2);
});
