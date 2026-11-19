<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\FakeAbsence;
use Tests\Feature\Workflow\Support\TestRequest;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    $this->w = World::build();
});

/** @return list<string> */
function eventTypes(ApprovalInstance $instance): array
{
    return $instance->events()->get()->map(fn ($e) => $e->type->value)->all();
}

it('snapshots the active chain and assigns the first step to the department manager', function () {
    Event::fake([StepActivated::class]);

    $instance = World::submit($this->w->employee);

    [$first, $second] = $instance->steps->all();
    expect($instance->status)->toBe(InstanceStatus::Pending)
        ->and($instance->requester_employee_id)->toBe($this->w->employee->id)
        ->and($instance->submitted_by_user_id)->toBe(World::user($this->w->employee)->id)
        ->and($instance->current_position)->toBe(1)
        ->and($first->status)->toBe(StepStatus::Pending)
        ->and($first->assigned_employee_id)->toBe($this->w->manager->id)
        ->and($first->assigned_department_id)->toBe($this->w->it->id)
        ->and($first->label_en)->toBe('Awaiting department manager')
        ->and($second->status)->toBe(StepStatus::Waiting)
        ->and($second->approver_role)->toBe('administration')
        ->and(eventTypes($instance))->toBe(['submitted', 'assigned']);

    Event::assertDispatched(StepActivated::class, fn (StepActivated $e) => $e->stepId === $first->id);
});

it('keeps the submitted steps when the chain is edited later (D1)', function () {
    $instance = World::submit($this->w->employee);
    $chain = ApprovalChain::query()->where('request_type', 'administrative_need')->sole();

    $chain->steps()->where('position', 2)->update(['approver_role' => 'ceo', 'label_ar' => 'تغيير']);

    expect($instance->steps()->where('position', 2)->sole()->approver_role)->toBe('administration');
});

it('refuses a request type without an active chain', function (bool $deleteSteps) {
    $chain = ApprovalChain::query()->where('request_type', 'administrative_need')->sole();
    $deleteSteps ? $chain->steps()->delete() : $chain->update(['is_active' => false]);

    expect(fn () => World::submit($this->w->employee))->toThrow(ValidationException::class, __('workflow.no_active_chain'));
})->with(['inactive chain' => [false], 'chain without steps' => [true]]);

it('refuses to submit the same subject twice', function () {
    $request = TestRequest::for($this->w->employee);
    World::engine()->submit($request, World::user($this->w->employee));

    expect(fn () => World::engine()->submit($request, World::user($this->w->employee)))
        ->toThrow(ValidationException::class, __('workflow.already_submitted'));
});

it('sends a manager’s own request to the parent department manager (R15)', function () {
    $instance = World::submit($this->w->manager);

    expect($instance->steps[0]->assigned_employee_id)->toBe($this->w->topManager->id)
        ->and($instance->steps[0]->assigned_department_id)->toBe($this->w->gm->id);
});

it('goes up the tree when the department has no usable manager', function (string $case) {
    match ($case) {
        'no manager' => $this->w->it->update(['manager_employee_id' => null]),
        'terminated manager' => $this->w->manager->update(['status' => 'terminated']),
        'disabled account' => World::user($this->w->manager)->update(['is_active' => false]),
        'no account' => World::user($this->w->manager)->delete(),
    };

    expect(World::submit($this->w->employee)->steps[0]->assigned_employee_id)->toBe($this->w->topManager->id);
})->with(['no manager', 'terminated manager', 'disabled account', 'no account']);

it('sends the manager step of a top-level manager to Administration', function () {
    $instance = World::submit($this->w->topManager);

    expect($instance->steps[0]->assigned_employee_id)->toBeNull()
        ->and($instance->steps[0]->assigned_role)->toBe('administration')
        ->and($instance->steps[0]->escalate_at)->toBeNull()
        ->and($instance->steps[0]->remind_at)->not->toBeNull();
});

it('skips a manager absent today without a delegate, but keeps one who has a delegate (R19)', function () {
    $absence = FakeAbsence::install();
    $absence->absent = [$this->w->manager->id];

    expect(World::submit($this->w->employee)->steps[0]->assigned_employee_id)->toBe($this->w->topManager->id);

    $delegate = World::employee($this->w->it);
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $delegate->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);

    expect(World::submit($this->w->employee)->steps[0]->assigned_employee_id)->toBe($this->w->manager->id);
});

it('ignores a delegate who is the requester when the manager is absent', function () {
    FakeAbsence::install()->absent = [$this->w->manager->id];
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $this->w->employee->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);

    expect(World::submit($this->w->employee)->steps[0]->assigned_employee_id)->toBe($this->w->topManager->id);
});

it('skips the manager step when a manager submits on behalf of their employee (D4, E9)', function () {
    $instance = World::submit($this->w->employee, World::user($this->w->topManager));

    expect($instance->steps[0]->status)->toBe(StepStatus::Skipped)
        ->and($instance->steps[0]->skip_reason)->toBe('submitted_on_behalf')
        ->and($instance->steps[1]->status)->toBe(StepStatus::Pending)
        ->and($instance->steps[1]->assigned_role)->toBe('administration')
        ->and($instance->submitted_by_user_id)->toBe(World::user($this->w->topManager)->id)
        ->and(eventTypes($instance))->toBe(['submitted_on_behalf', 'skipped', 'assigned']);
});

it('keeps the manager step when someone without manager rights submits on behalf', function () {
    $instance = World::submit($this->w->employee, $this->w->hr);

    expect($instance->steps[0]->status)->toBe(StepStatus::Pending)
        ->and($instance->steps[0]->assigned_employee_id)->toBe($this->w->manager->id)
        ->and(eventTypes($instance)[0])->toBe(ApprovalEventType::SubmittedOnBehalf->value);
});

it('sends a role step to Administration when the requester is the only user with the role (D3)', function () {
    TestRequest::$type = RequestType::Leave; // manager → hr
    $hrEmployee = Employee::query()->findOrFail($this->w->hr->employee_id);

    $instance = World::submit($hrEmployee);

    // HRD has no manager and is top-level → Administration for step 1; HR step → Administration (requester excluded),
    // but the administration user approves step 1 first, so at activation step 2 must go to the CEO (E1, E2).
    expect($instance->steps[0]->assigned_role)->toBe('administration');

    $after = World::engine()->approve($instance->steps[0], $this->w->admin);
    $hrStep = $after->steps[1];

    expect($hrStep->assigned_role)->toBe('ceo')
        ->and($after->events()->where('type', 'assigned')->get()->last()->meta)->toBe(['role' => 'ceo', 'reason' => 'no_eligible_approver']);
});

it('refuses the submission when nobody but the requester could approve a step (E2)', function () {
    $this->w->admin->delete();
    $this->w->ceo->delete();

    // The top manager is the only possible approver of their own request.
    expect(fn () => World::submit($this->w->topManager))
        ->toThrow(ValidationException::class, __('workflow.no_eligible_approver'));

    expect(ApprovalInstance::query()->count())->toBe(0);
});

it('assigns a later step only to people who did not approve an earlier one (E1)', function () {
    // The IT manager also holds the administration role; another administration user exists.
    World::user($this->w->manager)->assignRole('administration');

    $instance = World::submit($this->w->employee);
    $after = World::engine()->approve($instance->steps[0], World::user($this->w->manager));

    expect($after->steps[1]->assigned_role)->toBe('administration');

    expect(fn () => World::engine()->approve($after->steps[1], World::user($this->w->manager)))
        ->toThrow(AuthorizationException::class);

    World::engine()->approve($after->steps[1], $this->w->admin);
    expect(ApprovalInstanceStep::query()->find($after->steps[1]->id)?->decided_by_user_id)->toBe($this->w->admin->id);
});
