<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Enums\ComplaintStatus;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/*
| HTTP-level tests for the handler endpoints: assign, disclose, forward, take. Hidden → 404 (never 403), visible but
| not a handler (the complainant) → 403, authorization before validation, then the business 422s.
*/

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->unknown = '019a0000-0000-7000-8000-000000000000';
});

describe('assign', function () {
    beforeEach(function () {
        $this->c = CoreWorld::file($this->w->employee, [$this->w->itManager]); // confidential → hr + admin handle it
        $this->uri = "/api/v1/complaints/{$this->c->id}/assign";
    });

    it('lets a current handler assign to another current handler', function () {
        Sanctum::actingAs($this->w->hr);

        $this->postJson($this->uri, ['user_id' => $this->w->admin->id])->assertOk();
        expect($this->c->refresh()->handler_user_id)->toBe($this->w->admin->id)
            ->and($this->c->status)->toBe(ComplaintStatus::InProgress);
    });

    it('answers 404 to people who may not see it, also for an unknown id and before validation', function (string $who) {
        Sanctum::actingAs($this->w->{$who});

        $this->postJson($this->uri, [])->assertNotFound();
        $this->postJson("/api/v1/complaints/{$this->unknown}/assign", [])->assertNotFound();
    })->with(['opsWorker', 'colleague', 'itManager', 'ceo', 'auditor', 'sysadmin']);

    it('answers 403 to the complainant (visible, not a handler)', function () {
        Sanctum::actingAs($this->w->employee);

        $this->postJson($this->uri, ['user_id' => $this->w->admin->id])->assertForbidden();
    });

    it('validates the assignee', function () {
        Sanctum::actingAs($this->w->hr);

        $this->postJson($this->uri, [])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($this->uri, ['user_id' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($this->uri, ['user_id' => $this->w->ceo->id])->assertUnprocessable()->assertJsonValidationErrors('user_id'); // not a handler
        expect($this->c->refresh()->handler_user_id)->toBeNull();
    });
});

describe('disclose', function () {
    beforeEach(function () {
        $this->c = CoreWorld::file($this->w->employee, [$this->w->colleague]); // normal → the IT manager handles it
        $this->uri = "/api/v1/complaints/{$this->c->id}/disclose";
    });

    it('discloses the outcome to an accused person after closing', function () {
        app(CloseComplaint::class)->handle($this->c, $this->w->itManager, 'Settled');
        Sanctum::actingAs($this->w->itManager);

        $this->postJson($this->uri, ['disclose_to' => [$this->w->colleague->employee_id]])->assertOk();

        Sanctum::actingAs($this->w->colleague);
        $this->getJson("/api/v1/complaints/{$this->c->id}")->assertOk()->assertJsonPath('data.viewer_role', 'disclosed');
    });

    it('answers 404 to people who may not see it, before validation', function (string $who) {
        Sanctum::actingAs($this->w->{$who});

        $this->postJson($this->uri, [])->assertNotFound();
        $this->postJson("/api/v1/complaints/{$this->unknown}/disclose", [])->assertNotFound();
    })->with(['colleague', 'opsWorker', 'hr', 'admin', 'ceo', 'auditor']);

    it('answers 403 to the complainant', function () {
        app(CloseComplaint::class)->handle($this->c, $this->w->itManager, 'Settled');
        Sanctum::actingAs($this->w->employee);

        $this->postJson($this->uri, ['disclose_to' => [$this->w->colleague->employee_id]])->assertForbidden();
    });

    it('validates: a list is required, only after closing, only accused people or their manager', function () {
        Sanctum::actingAs($this->w->itManager);

        $this->postJson($this->uri, [])->assertUnprocessable()->assertJsonValidationErrors('disclose_to');
        $this->postJson($this->uri, ['disclose_to' => ['x']])->assertUnprocessable()->assertJsonValidationErrors('disclose_to.0');
        $this->postJson($this->uri, ['disclose_to' => [$this->w->colleague->employee_id]])->assertUnprocessable()->assertJsonValidationErrors('complaint'); // still open

        app(CloseComplaint::class)->handle($this->c, $this->w->itManager, 'Settled');
        $this->postJson($this->uri, ['disclose_to' => [$this->w->opsWorker->employee_id]])->assertUnprocessable()->assertJsonValidationErrors('disclose_to.0');
    });
});

describe('forward and take', function () {
    beforeEach(function () {
        $this->c = CoreWorld::file($this->w->employee, [$this->w->colleague]); // normal → the IT manager
    });

    it('answers 404 to non-handlers and 403 to the complainant', function (string $action) {
        foreach (['colleague', 'opsWorker', 'hr', 'admin', 'ceo', 'auditor'] as $who) {
            Sanctum::actingAs($this->w->{$who});
            $this->postJson("/api/v1/complaints/{$this->c->id}/{$action}")->assertNotFound();
        }

        Sanctum::actingAs($this->w->itManager);
        $this->postJson("/api/v1/complaints/{$this->unknown}/{$action}")->assertNotFound();

        Sanctum::actingAs($this->w->employee);
        $this->postJson("/api/v1/complaints/{$this->c->id}/{$action}")->assertForbidden();
        expect($this->c->refresh()->status)->toBe(ComplaintStatus::Open);
    })->with(['forward', 'take']);

    it('lets the handler take it, and forward a normal complaint (but not a confidential one)', function () {
        Sanctum::actingAs($this->w->itManager);
        $this->postJson("/api/v1/complaints/{$this->c->id}/take")->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson("/api/v1/complaints/{$this->c->id}/forward")->assertOk();

        $confidential = CoreWorld::file($this->w->employee, [$this->w->itManager]);
        Sanctum::actingAs($this->w->hr);
        $this->postJson("/api/v1/complaints/{$confidential->id}/forward")->assertUnprocessable()->assertJsonValidationErrors('complaint');
    });
});
