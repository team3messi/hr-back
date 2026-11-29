<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\Performance\Actions\AcknowledgeEvaluation;
use Modules\Performance\Actions\CommentOnEvaluation;
use Modules\Performance\Actions\ReopenEvaluation;
use Modules\Performance\Actions\RespondToEvaluation;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Contracts\EvaluationProgress;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Events\EvaluationCommented;
use Modules\Performance\Events\EvaluationReopened;
use Modules\Performance\Events\EvaluationSubmitted;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;
use Tests\Feature\Performance\Support\PerfWorld;

beforeEach(function () {
    $this->travelTo('2026-12-01 09:00:00');
    $this->w = PerfWorld::build();
    $this->cycle = PerfWorld::open();
    $this->form = PerfWorld::formOf($this->w->alice, $this->cycle);
});

function scoresBody($cycle, int $grade = 8): array
{
    return ['scores' => array_map(fn ($id) => ['criterion_id' => $id, 'grade' => $grade], $cycle->criterionIds())];
}

it('lets the evaluator grade and submit; freezes the attendance; the employee sees it only once submitted', function () {
    Event::fake([EvaluationSubmitted::class]);

    Sanctum::actingAs($this->w->alice);
    $this->getJson("/api/v1/evaluations/{$this->form->id}")->assertNotFound();

    Sanctum::actingAs($this->w->itManager);
    $this->putJson("/api/v1/evaluations/{$this->form->id}/scores", ['scores' => [['criterion_id' => $this->cycle->criterionIds()[0], 'grade' => 10]]])
        ->assertOk()->assertJsonPath('data.scores.0.grade', 10)->assertJsonPath('data.scores.1.grade', null);

    $this->postJson("/api/v1/evaluations/{$this->form->id}/submit")->assertUnprocessable()->assertJsonValidationErrors('scores');

    $this->putJson("/api/v1/evaluations/{$this->form->id}/scores", scoresBody($this->cycle))->assertOk();
    $this->postJson("/api/v1/evaluations/{$this->form->id}/submit")->assertOk()
        ->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.scores.0.grade_label', 'Very good')
        ->assertJsonStructure(['data' => ['attendance' => ['present_days', 'late_minutes']]]);

    Event::assertDispatched(EvaluationSubmitted::class, fn ($e) => $e->evaluationId === $this->form->id && $e->evaluatorEmployeeId === $this->w->itManager->employee_id);

    $this->putJson("/api/v1/evaluations/{$this->form->id}/scores", scoresBody($this->cycle, 1))->assertUnprocessable(); // locked

    Sanctum::actingAs($this->w->alice);
    $this->getJson("/api/v1/evaluations/{$this->form->id}")->assertOk()->assertJsonPath('data.status', 'submitted');
});

it('shows evaluations only to the employee, their manager(s) and Admin/HR, never the CEO (M3)', function () {
    app(SaveEvaluationScores::class)->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Good));
    app(SubmitEvaluation::class)->handle($this->form, $this->w->itManager);

    foreach (['alice' => 200, 'itManager' => 200, 'gmManager' => 200, 'hr' => 200, 'admin' => 200, 'bob' => 404, 'carol' => 404, 'ceo' => 404, 'auditor' => 404] as $who => $status) {
        Sanctum::actingAs($this->w->{$who});
        $this->getJson("/api/v1/evaluations/{$this->form->id}")->assertStatus($status);
    }

    Sanctum::actingAs($this->w->bob);
    expect(collect($this->getJson('/api/v1/evaluations')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($this->form->id);

    Sanctum::actingAs($this->w->itManager);
    $this->getJson('/api/v1/evaluations?scope=to_evaluate')->assertOk()->assertJsonCount(2, 'data'); // alice + bob
});

it('excludes a draft with a reason (done for completion)', function () {
    Sanctum::actingAs($this->w->itManager);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/exclude", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/evaluations/{$this->form->id}/exclude", ['reason' => 'Full-month leave'])->assertOk()->assertJsonPath('data.status', 'excluded');

    $progress = app(EvaluationProgress::class)->forEvaluator($this->cycle->id, $this->w->itManager->employee_id);
    expect($progress->total)->toBe(2)->and($progress->excluded)->toBe(1)->and($progress->remaining())->toBe(1);
});

it('lets performance.manage reopen until acknowledged (audited), never the evaluator', function () {
    Event::fake([EvaluationReopened::class]);
    app(SaveEvaluationScores::class)->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Good));
    app(SubmitEvaluation::class)->handle($this->form, $this->w->itManager);

    Sanctum::actingAs($this->w->itManager);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reopen", [])->assertForbidden();

    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reopen", ['reason' => 'Wrong person evaluated'])->assertOk()->assertJsonPath('data.status', 'draft');
    Event::assertDispatched(EvaluationReopened::class);

    $audit = AuditLog::query()->where('subject_id', $this->form->id)->sole();
    expect($audit->meta)->toMatchArray(['operation' => 'evaluation_reopened'])->and($audit->new_values)->toBe(['status' => 'draft'])
        ->and(json_encode($audit->toArray()))->not->toContain('"grade"');

    app(SubmitEvaluation::class)->handle($this->form, $this->w->itManager);
    app(AcknowledgeEvaluation::class)->handle($this->form, $this->w->alice);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reopen", ['reason' => 'x'])->assertUnprocessable();
});

it('lets the employee acknowledge and comment / object once within 5 working days; HR responds once', function () {
    Event::fake([EvaluationCommented::class]);
    app(SaveEvaluationScores::class)->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Acceptable));
    app(SubmitEvaluation::class)->handle($this->form, $this->w->itManager);

    Sanctum::actingAs($this->w->itManager);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/acknowledge")->assertForbidden();
    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/hr-response", ['response' => 'Noted'])->assertUnprocessable();

    Sanctum::actingAs($this->w->alice);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/acknowledge")->assertOk()->assertJsonPath('data.status', 'acknowledged');
    $this->postJson("/api/v1/evaluations/{$this->form->id}/comment", ['comment' => 'I disagree', 'is_objection' => true])->assertOk()
        ->assertJsonPath('data.employee_comment', 'I disagree')->assertJsonPath('data.is_objection', true);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/comment", ['comment' => 'Again'])->assertUnprocessable();
    Event::assertDispatched(EvaluationCommented::class, fn ($e) => $e->isObjection);

    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/hr-response", ['response' => 'Reviewed with your manager'])->assertOk()
        ->assertJsonPath('data.hr_response', 'Reviewed with your manager');
    $this->postJson("/api/v1/evaluations/{$this->form->id}/hr-response", ['response' => 'Again'])->assertUnprocessable();

    Sanctum::actingAs($this->w->itManager);
    $this->getJson("/api/v1/evaluations/{$this->form->id}")->assertOk()->assertJsonPath('data.hr_response', 'Reviewed with your manager')
        ->assertJsonPath('data.scores.0.grade', 4); // Grade::Acceptable (2 of 5 was 4 of 10)
});

it('closes the comment window after 5 working days', function () {
    app(SaveEvaluationScores::class)->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Good));
    app(SubmitEvaluation::class)->handle($this->form, $this->w->itManager);

    $this->travelTo('2026-12-09 09:00:00'); // Tue 1 + 5 working days (Fri off) = Mon 7; 9th is past
    Sanctum::actingAs($this->w->alice);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/comment", ['comment' => 'Late'])->assertUnprocessable()->assertJsonValidationErrors('comment');
});

it('lets Administration fill a top-level manager\'s form, and reassign a draft to another evaluator', function () {
    $top = PerfWorld::formOf($this->w->gmManager, $this->cycle);

    Sanctum::actingAs($this->w->admin);
    $this->putJson("/api/v1/evaluations/{$top->id}/scores", scoresBody($this->cycle, 5))->assertOk();
    $this->postJson("/api/v1/evaluations/{$top->id}/submit")->assertOk();

    $this->postJson("/api/v1/evaluations/{$this->form->id}/reassign", ['evaluator_employee_id' => $this->w->gmManager->employee_id])
        ->assertOk()->assertJsonPath('data.evaluator.id', $this->w->gmManager->employee_id);

    Sanctum::actingAs($this->w->itManager);
    $this->putJson("/api/v1/evaluations/{$this->form->id}/scores", scoresBody($this->cycle))->assertForbidden();

    Sanctum::actingAs($this->w->gmManager); // never their own form
    $this->putJson("/api/v1/evaluations/{$top->id}/scores", scoresBody($this->cycle))->assertForbidden();
});

it('answers 404 to someone who may not see the evaluation, before validating', function () {
    Sanctum::actingAs($this->w->bob);

    $this->putJson("/api/v1/evaluations/{$this->form->id}/scores", [])->assertNotFound();
    $this->postJson('/api/v1/evaluations/019a0000-0000-7000-8000-000000000000/submit')->assertNotFound();
});

it('moves the comment and HR response to the history on reopen and opens a fresh window from the resubmission', function () {
    $save = app(SaveEvaluationScores::class);
    $submit = app(SubmitEvaluation::class);
    $save->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Weak));
    $submit->handle($this->form, $this->w->itManager);
    app(CommentOnEvaluation::class)->handle($this->form, $this->w->alice, 'Unfair', true);
    app(RespondToEvaluation::class)->handle($this->form, $this->w->hr, 'Asked the manager to review');

    $this->travelTo('2026-12-10 09:00:00'); // past the first window
    app(ReopenEvaluation::class)->handle($this->form, $this->w->admin, 'Objection accepted');
    $reopened = $this->form->refresh();

    expect($reopened->employee_comment)->toBeNull()->and($reopened->hr_response)->toBeNull()->and($reopened->is_objection)->toBeFalse()
        ->and($reopened->comment_history)->toHaveCount(1)
        ->and($reopened->comment_history[0])->toMatchArray(['comment' => 'Unfair', 'is_objection' => true, 'hr_response' => 'Asked the manager to review']);

    $save->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Good));
    $submit->handle($this->form, $this->w->itManager);

    Sanctum::actingAs($this->w->alice);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/comment", ['comment' => 'Thanks'])->assertOk()
        ->assertJsonPath('data.employee_comment', 'Thanks')
        ->assertJsonPath('data.comment_history.0.comment', 'Unfair')
        ->assertJsonPath('data.comment_history.0.hr_response', 'Asked the manager to review');

    foreach (['itManager' => 200, 'hr' => 200, 'bob' => 404, 'ceo' => 404] as $who => $status) {
        Sanctum::actingAs($this->w->{$who});
        $response = $this->getJson("/api/v1/evaluations/{$this->form->id}")->assertStatus($status);
        if ($status === 200) {
            $response->assertJsonCount(1, 'data.comment_history');
        }
    }
});

it('refuses to reopen a form once its year is frozen', function () {
    app(SaveEvaluationScores::class)->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Good));
    app(SubmitEvaluation::class)->handle($this->form, $this->w->itManager);
    $dec = PerfWorld::cycle(2026, 12);
    DepartmentCycle::query()->create(['cycle_id' => $dec->id, 'department_id' => $this->w->it->id, 'completed_at' => now()]);

    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reopen", ['reason' => 'Late fix'])->assertUnprocessable()
        ->assertJsonValidationErrors('evaluation');
});

it('takes the comment window from the setting (V14)', function () {
    app(Settings::class)->set('performance_comment_window_working_days', 2);
    app(SaveEvaluationScores::class)->handle($this->form, $this->w->itManager, PerfWorld::grades($this->cycle, Grade::Good));
    app(SubmitEvaluation::class)->handle($this->form, $this->w->itManager); // Tue 1 Dec

    expect(app(CommentOnEvaluation::class)->deadline($this->form->refresh()))->toBe('2026-12-03');

    $this->travelTo('2026-12-05 09:00:00'); // Sat 5: past Thu 3
    Sanctum::actingAs($this->w->alice);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/comment", ['comment' => 'Late'])->assertUnprocessable()->assertJsonValidationErrors('comment');
});
