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
        ->and($second->approver_role)->toBe('hr')
        ->and(eventTypes($instance))->toBe(['submitted', 'assigned']);

    Event::assertDispatched(StepActivated::class, fn (StepActivated $e) => $e->stepId === $first->id);
});

it('keeps the submitted steps when the chain is edited later (D1)', function () {
    $instance = World::submit($this->w->employee);
    $chain = ApprovalChain::query()->where('request_type', 'administrative_need')->sole();

    $chain->steps()->where('position', 2)->update(['approver_role' => 'ceo', 'label_ar' => 'تغيير']);

    expect($instance->steps()->where('position', 2)->sole()->approver_role)->toBe('hr');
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

it('skips the manager step of a manager’s own request: straight to HR, never the parent manager (V29)', function () {
    $instance = World::submit($this->w->manager);

    expect($instance->steps[0]->status)->toBe(StepStatus::Skipped)
        ->and($instance->steps[0]->skip_reason)->toBe('no_department_manager')
        ->and($instance->steps[1]->status)->toBe(StepStatus::Pending)
        ->and($instance->steps[1]->assigned_role)->toBe('hr')
        ->and(collect($instance->steps)->pluck('assigned_employee_id')->filter()->all())->toBe([]);
});

it('skips the manager step when the department has no usable manager: straight to HR, never up the tree (V29)', function (string $case) {
    match ($case) {
        'no manager' => $this->w->it->update(['manager_employee_id' => null]),
        'terminated manager' => $this->w->manager->update(['status' => 'terminated']),
        'disabled account' => World::user($this->w->manager)->update(['is_active' => false]),
        'no account' => World::user($this->w->manager)->delete(),
    };

    $instance = World::submit($this->w->employee);

    expect($instance->steps[0]->status)->toBe(StepStatus::Skipped)
        ->and($instance->steps[0]->skip_reason)->toBe('no_department_manager')
        ->and($instance->steps[1]->assigned_role)->toBe('hr');
})->with(['no manager', 'terminated manager', 'disabled account', 'no account']);

it('skips the manager step of a top-level manager’s own request (V29)', function () {
    $instance = World::submit($this->w->topManager);

    expect($instance->steps[0]->status)->toBe(StepStatus::Skipped)
        ->and($instance->steps[1]->assigned_role)->toBe('hr')
        ->and($instance->steps[1]->escalate_at)->toBeNull()
        ->and($instance->steps[1]->remind_at)->not->toBeNull();
});

it('keeps the step with a manager who is on leave today (V12 reverses R19): they decide from anywhere', function () {
    FakeAbsence::install()->absent = [$this->w->manager->id];

    expect(World::submit($this->w->employee)->steps[0]->assigned_employee_id)->toBe($this->w->manager->id);

    // With or without a delegate, and even when the delegate is the requester.
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $this->w->employee->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);
    expect(World::submit($this->w->employee)->steps[0]->assigned_employee_id)->toBe($this->w->manager->id);
});

it('skips the manager step when a manager submits on behalf of their employee (D4, E9)', function () {
    $instance = World::submit($this->w->employee, World::user($this->w->topManager));

    expect($instance->steps[0]->status)->toBe(StepStatus::Skipped)
        ->and($instance->steps[0]->skip_reason)->toBe('submitted_on_behalf')
        ->and($instance->steps[1]->status)->toBe(StepStatus::Pending)
        ->and($instance->steps[1]->assigned_role)->toBe('hr')
        ->and($instance->submitted_by_user_id)->toBe(World::user($this->w->topManager)->id)
        ->and(eventTypes($instance))->toBe(['submitted_on_behalf', 'skipped', 'assigned']);
});

it('keeps the manager step when someone without manager rights submits on behalf', function () {
    $instance = World::submit($this->w->employee, $this->w->hr);

    expect($instance->steps[0]->status)->toBe(StepStatus::Pending)
        ->and($instance->steps[0]->assigned_employee_id)->toBe($this->w->manager->id)
        ->and(eventTypes($instance)[0])->toBe(ApprovalEventType::SubmittedOnBehalf->value);
});

it('gives an HR member’s own request to another available HR member, else the Deputy CEO, never the CEO (V29)', function () {
    TestRequest::$type = RequestType::Leave; // manager → hr
    $hrEmployee = Employee::query()->findOrFail($this->w->hr->employee_id);

    // HRD has no manager: the manager step is skipped; the HR step goes to HR (the other HR member may decide).
    $instance = World::submit($hrEmployee);
    expect($instance->steps[0]->status)->toBe(StepStatus::Skipped)
        ->and($instance->steps[1]->assigned_role)->toBe('hr');

    // The other HR member is on approved leave today: the Deputy CEO decides, never the CEO.
    $deputy = World::user(World::employee($this->w->hrd, ['deputy_ceo']));
    FakeAbsence::install()->absent = [$this->w->admin->employee_id];
    $second = World::submit(Employee::query()->findOrFail($this->w->hr->employee_id));
    expect($second->steps[1]->assigned_role)->toBe('deputy_ceo')
        ->and(World::engine()->approve($second->steps[1], $deputy)->status->value)->toBe('approved');
    expect(fn () => World::engine()->approve($instance->steps[1], $this->w->ceo))->toThrow(AuthorizationException::class);
});

it('refuses the submission when nobody but the requester could approve a step (E2)', function () {
    $this->w->admin->delete();
    $this->w->hr->update(['is_active' => false]); // no other HR user (Administration = HR now)
    $this->w->ceo->delete();

    // The top manager is the only possible approver of their own request.
    expect(fn () => World::submit($this->w->topManager))
        ->toThrow(ValidationException::class, __('workflow.no_eligible_approver'));

    expect(ApprovalInstance::query()->count())->toBe(0);
});

it('assigns a later step only to people who did not approve an earlier one (E1)', function () {
    // The IT manager also holds the HR role; another HR user exists.
    World::user($this->w->manager)->assignRole('hr');

    $instance = World::submit($this->w->employee);
    $after = World::engine()->approve($instance->steps[0], World::user($this->w->manager));

    expect($after->steps[1]->assigned_role)->toBe('hr');

    expect(fn () => World::engine()->approve($after->steps[1], World::user($this->w->manager)))
        ->toThrow(AuthorizationException::class);

    World::engine()->approve($after->steps[1], $this->w->admin);
    expect(ApprovalInstanceStep::query()->find($after->steps[1]->id)?->decided_by_user_id)->toBe($this->w->admin->id);
});
