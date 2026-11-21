<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Performance\Actions\CommentOnEvaluation;
use Modules\Performance\Actions\ReassignEvaluator;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Services\EvaluationAccess;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Performance\Support\PerfWorld;

/*
| comment / exclude / hr-response / reassign: someone who may not see the evaluation → 404 (also for an unknown id),
| someone who sees it but may not do this → 403; both before validation (empty bodies), and nothing changes.
*/

beforeEach(function () {
    $this->travelTo('2026-12-01 09:00:00');
    $this->w = PerfWorld::build();
    $this->cycle = PerfWorld::open();
    $this->form = PerfWorld::formOf($this->w->alice, $this->cycle);
    $this->unknown = '019a0000-0000-7000-8000-000000000000';
});

function submitAliceForm($test): void
{
    app(SaveEvaluationScores::class)->handle($test->form, $test->w->itManager, PerfWorld::grades($test->cycle, Grade::Good));
    app(SubmitEvaluation::class)->handle($test->form, $test->w->itManager);
}

it('answers 404 to strangers on every action, also for an unknown id', function (string $action) {
    submitAliceForm($this);

    foreach (['bob', 'carol', 'ceo', 'auditor'] as $who) {
        Sanctum::actingAs($this->w->{$who});
        $this->postJson("/api/v1/evaluations/{$this->form->id}/{$action}", [])->assertNotFound();
        $this->postJson("/api/v1/evaluations/{$this->unknown}/{$action}", [])->assertNotFound();
    }
})->with(['comment', 'exclude', 'hr-response', 'reassign']);

it('lets only the employee comment (403 for their managers and HR)', function () {
    submitAliceForm($this);

    foreach (['itManager', 'gmManager', 'hr', 'admin'] as $who) {
        Sanctum::actingAs($this->w->{$who});
        $this->postJson("/api/v1/evaluations/{$this->form->id}/comment", [])->assertForbidden();
    }

    expect($this->form->refresh()->commented_at)->toBeNull();
});

it('lets only the evaluator exclude (403 for the manager above and HR)', function () {
    foreach (['gmManager', 'hr', 'admin'] as $who) {
        Sanctum::actingAs($this->w->{$who});
        $this->postJson("/api/v1/evaluations/{$this->form->id}/exclude", [])->assertForbidden();
    }

    Sanctum::actingAs($this->w->alice); // own draft: invisible to the employee
    $this->postJson("/api/v1/evaluations/{$this->form->id}/exclude", [])->assertNotFound();

    expect($this->form->refresh()->status)->toBe(EvaluationStatus::Draft);
});

it('lets only evaluations.respond respond (403 for the employee and the managers)', function () {
    submitAliceForm($this);
    app(CommentOnEvaluation::class)->handle($this->form, $this->w->alice, 'I object', true);

    foreach (['alice', 'itManager', 'gmManager'] as $who) {
        Sanctum::actingAs($this->w->{$who});
        $this->postJson("/api/v1/evaluations/{$this->form->id}/hr-response", [])->assertForbidden();
    }

    expect($this->form->refresh()->hr_response)->toBeNull();
});

it('never lets HR respond on their own evaluation', function () {
    $own = PerfWorld::formOf($this->w->hr, $this->cycle); // HR sits in OPS: evaluated by Administration
    app(SaveEvaluationScores::class)->handle($own, $this->w->admin, PerfWorld::grades($this->cycle, Grade::Good));
    app(SubmitEvaluation::class)->handle($own, $this->w->admin);
    app(CommentOnEvaluation::class)->handle($own, $this->w->hr, 'Mine', false);

    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/evaluations/{$own->id}/hr-response", ['response' => 'Self'])->assertForbidden();
});

it('lets only performance.manage reassign (403 for the evaluator and the manager above)', function () {
    foreach (['itManager', 'gmManager'] as $who) {
        Sanctum::actingAs($this->w->{$who});
        $this->postJson("/api/v1/evaluations/{$this->form->id}/reassign", [])->assertForbidden();
    }

    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reassign", [])->assertUnprocessable()->assertJsonValidationErrors('evaluator_employee_id');

    expect($this->form->refresh()->evaluator_employee_id)->toBe($this->w->itManager->employee_id);
});

it('reassigns only to one of the employee\'s managers up the tree, or an HR member (G-12)', function () {
    Sanctum::actingAs($this->w->admin);

    $this->postJson("/api/v1/evaluations/{$this->form->id}/reassign", ['evaluator_employee_id' => $this->w->carol->employee_id])
        ->assertUnprocessable()->assertJsonValidationErrors('evaluator_employee_id');
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reassign", ['evaluator_employee_id' => $this->w->alice->employee_id])
        ->assertUnprocessable();
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reassign", ['evaluator_employee_id' => $this->w->gmManager->employee_id])->assertOk();
    $this->postJson("/api/v1/evaluations/{$this->form->id}/reassign", ['evaluator_employee_id' => $this->w->hr->employee_id])->assertOk();
});

it('takes an evaluator\'s access away once they are neither a manager of the employee nor in HR (G-12)', function () {
    app(ReassignEvaluator::class)->handle($this->form, $this->w->admin, PerfWorld::employee($this->w->hr));
    $access = app(EvaluationAccess::class);
    expect($access->canView($this->w->hr, $this->form->refresh()))->toBeTrue();

    $this->w->hr->syncRoles(['employee']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $former = $this->w->hr->fresh();

    expect($access->canView($former, $this->form))->toBeFalse()
        ->and($access->canEvaluate($former, $this->form))->toBeFalse();
});
