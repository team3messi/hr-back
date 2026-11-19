<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\TestRequest;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->travelTo('2026-11-19 10:00:00');
    $this->w = World::build();
    $this->instance = World::submit($this->w->employee);
});

describe('GET approvals/inbox', function () {
    it('lists the steps assigned to me with the request summary', function () {
        Sanctum::actingAs(World::user($this->w->manager));

        $this->getJson('/api/v1/approvals/inbox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.step.id', $this->instance->steps[0]->id)
            ->assertJsonPath('data.0.acting_as', 'assignee')
            ->assertJsonPath('data.0.request.request_type', 'administrative_need')
            ->assertJsonPath('data.0.request.subject_id', $this->instance->subject_id)
            ->assertJsonPath('data.0.request.requester.id', $this->w->employee->id)
            ->assertJsonPath('data.0.request.requester.department.id', $this->w->it->id);
    });

    it('shows the steps of a manager who delegated to me today', function () {
        $delegate = World::employee($this->w->it);
        Delegation::query()->create([
            'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $delegate->id,
            'starts_on' => '2026-11-19', 'ends_on' => '2026-11-19',
        ]);
        Sanctum::actingAs(World::user($delegate));

        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.acting_as', 'delegate');

        $this->travelTo('2026-11-20 10:00:00');
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(0, 'data');
    });

    it('shows role steps to every user with the role, but never their own requests nor ones they approved earlier', function () {
        World::user($this->w->manager)->assignRole('administration');
        $after = World::engine()->approve($this->instance->steps[0], World::user($this->w->manager));

        Sanctum::actingAs($this->w->admin);
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.step.id', $after->steps[1]->id)
            ->assertJsonPath('data.0.acting_as', 'role');

        Sanctum::actingAs(World::user($this->w->manager)); // E1: approved step 1
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(0, 'data');

        World::user($this->w->employee)->assignRole('administration'); // D3: own request
        Sanctum::actingAs(World::user($this->w->employee));
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(0, 'data');
    });

    it('hides the role step from the manager who submitted on behalf (manager step skipped)', function () {
        World::user($this->w->topManager)->assignRole('administration');
        World::submit($this->w->employee, World::user($this->w->topManager));

        Sanctum::actingAs(World::user($this->w->topManager));
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->w->admin);
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(1, 'data');
    });

    it('filters by request type', function () {
        TestRequest::$type = RequestType::Leave;
        World::submit($this->w->employee);
        Sanctum::actingAs(World::user($this->w->manager));

        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/approvals/inbox?request_type=leave')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.request.request_type', 'leave');
        $this->getJson('/api/v1/approvals/inbox?request_type=nope')->assertUnprocessable()->assertJsonValidationErrors('request_type');
    });

    it('is empty for someone with nothing to decide', function () {
        Sanctum::actingAs(World::user($this->w->employee));
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonCount(0, 'data');
    });
});

it('requires authentication for the workflow endpoints', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/approvals/inbox'],
    ['POST', '/api/v1/approval-steps/019a0000-0000-7000-8000-000000000000/approve'],
    ['GET', '/api/v1/approval-chains'],
    ['GET', '/api/v1/delegations'],
]);

describe('POST approval-steps/{id}/approve and reject', function () {
    it('approves and returns the request approval with steps and timeline', function () {
        Sanctum::actingAs(World::user($this->w->manager));

        $this->postJson("/api/v1/approval-steps/{$this->instance->steps[0]->id}/approve", ['note' => 'Fine'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.current_position', 2)
            ->assertJsonPath('data.steps.0.status', 'approved')
            ->assertJsonPath('data.steps.0.note', 'Fine')
            ->assertJsonPath('data.steps.0.decided_by.id', World::user($this->w->manager)->id)
            ->assertJsonPath('data.steps.1.status', 'pending')
            ->assertJsonPath('data.steps.1.assigned_role', 'administration')
            ->assertJsonPath('data.timeline.2.type', 'approved');
    });

    it('rejects with a required reason', function () {
        Sanctum::actingAs(World::user($this->w->manager));
        $uri = "/api/v1/approval-steps/{$this->instance->steps[0]->id}/reject";

        $this->postJson($uri, [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($uri, ['reason' => 'Budget'])->assertOk()->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.steps.0.note', 'Budget');
    });

    it('forbids users who may not decide the step (403)', function () {
        Sanctum::actingAs($this->w->hr);

        $this->postJson("/api/v1/approval-steps/{$this->instance->steps[0]->id}/approve")->assertForbidden();
    });

    it('answers 422 when the step was already decided', function () {
        Sanctum::actingAs(World::user($this->w->manager));
        $uri = "/api/v1/approval-steps/{$this->instance->steps[0]->id}/approve";

        $this->postJson($uri)->assertOk();
        $this->postJson($uri)->assertUnprocessable()->assertJsonPath('errors.step.0', __('workflow.step_not_pending'));
    });

    it('answers 404 for an unknown step', function () {
        Sanctum::actingAs(World::user($this->w->manager));

        $this->postJson('/api/v1/approval-steps/019a0000-0000-7000-8000-000000000000/approve')->assertNotFound();
    });
});
