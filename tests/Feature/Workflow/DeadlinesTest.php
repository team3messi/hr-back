<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Modules\Calendar\Models\Holiday;
use Modules\Workflow\Events\StepActivated;
use Modules\Workflow\Events\StepEscalated;
use Modules\Workflow\Events\StepReminded;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\FakeAbsence;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->travelTo('2026-11-19 10:00:00'); // Thursday; default weekend = Friday
    $this->w = World::build();
});

function managerStep(ApprovalInstance $instance): ApprovalInstanceStep
{
    return ApprovalInstanceStep::query()->where('approval_instance_id', $instance->id)->where('position', 1)->sole();
}

it('precomputes the reminder (2) and escalation (3) times in working days, same time of day (R17)', function () {
    $step = World::submit($this->w->employee)->steps[0];

    // Thu 19 → (Fri 20 weekend) Sat 21, Sun 22 → remind; Mon 23 → escalate.
    expect($step->remind_at?->toDateTimeString())->toBe('2026-11-22 10:00:00')
        ->and($step->escalate_at?->toDateTimeString())->toBe('2026-11-23 10:00:00');
});

it('skips holidays when computing the deadlines', function () {
    Holiday::factory()->create(['starts_on' => '2026-11-21', 'ends_on' => '2026-11-22']);

    $step = World::submit($this->w->employee)->steps[0];

    expect($step->remind_at?->toDateTimeString())->toBe('2026-11-24 10:00:00')
        ->and($step->escalate_at?->toDateTimeString())->toBe('2026-11-25 10:00:00');
});

it('sends the reminder once when due', function () {
    Event::fake([StepReminded::class]);
    $instance = World::submit($this->w->employee);

    $this->travelTo('2026-11-22 09:59:00');
    $this->artisan('workflow:process-deadlines')->expectsOutput('Reminded: 0, escalated: 0.')->assertSuccessful();

    $this->travelTo('2026-11-22 10:00:00');
    $this->artisan('workflow:process-deadlines')->expectsOutput('Reminded: 1, escalated: 0.')->assertSuccessful();
    $this->artisan('workflow:process-deadlines')->expectsOutput('Reminded: 0, escalated: 0.')->assertSuccessful();

    expect(managerStep($instance)->reminded_at?->toDateTimeString())->toBe('2026-11-22 10:00:00')
        ->and($instance->events()->where('type', 'reminded')->sole()->to_employee_id)->toBe($this->w->manager->id);
    Event::assertDispatchedTimes(StepReminded::class, 1);
});

it('escalates an overdue manager step to the next manager up and restarts the clock, then to Administration', function () {
    Event::fake([StepEscalated::class, StepActivated::class]);
    $instance = World::submit($this->w->employee);

    // Escalation runs first and restarts the clock, so the moved step is not also reminded in this run.
    $this->travelTo('2026-11-23 10:00:00');
    $this->artisan('workflow:process-deadlines')->expectsOutput('Reminded: 0, escalated: 1.');

    $step = managerStep($instance);
    expect($step->assigned_employee_id)->toBe($this->w->topManager->id)
        ->and($step->assigned_department_id)->toBe($this->w->gm->id)
        ->and($step->escalation_level)->toBe(1)
        ->and($step->activated_at?->toDateTimeString())->toBe('2026-11-23 10:00:00')
        ->and($step->reminded_at)->toBeNull()
        ->and($step->remind_at?->toDateTimeString())->toBe('2026-11-25 10:00:00')
        ->and($step->escalate_at?->toDateTimeString())->toBe('2026-11-26 10:00:00');

    $escalated = $instance->events()->where('type', 'escalated')->sole();
    expect($escalated->from_employee_id)->toBe($this->w->manager->id)->and($escalated->to_employee_id)->toBe($this->w->topManager->id);
    Event::assertDispatched(StepEscalated::class);

    // The previous manager can no longer decide; the new one can.
    expect(fn () => World::engine()->approve($step, World::user($this->w->manager)))->toThrow(AuthorizationException::class);

    $this->travelTo('2026-11-26 10:00:00');
    $this->artisan('workflow:process-deadlines');

    $step = managerStep($instance);
    expect($step->assigned_employee_id)->toBeNull()
        ->and($step->assigned_role)->toBe('administration')
        ->and($step->escalation_level)->toBe(2)
        ->and($step->escalate_at)->toBeNull();

    // No further escalation from Administration.
    $this->travelTo('2026-12-30 10:00:00');
    $this->artisan('workflow:process-deadlines');
    expect(managerStep($instance)->escalation_level)->toBe(2);

    World::engine()->approve($step, $this->w->admin);
});

it('never escalates the final role step (D11) but reminds it', function () {
    $instance = World::submit($this->w->employee);
    $after = World::engine()->approve($instance->steps[0], World::user($this->w->manager));
    $roleStep = $after->steps[1];

    expect($roleStep->escalate_at)->toBeNull()->and($roleStep->remind_at)->not->toBeNull();

    $this->travelTo('2026-12-30 10:00:00');
    $this->artisan('workflow:process-deadlines')->expectsOutput('Reminded: 1, escalated: 0.');
});

it('does not touch decided steps', function () {
    $instance = World::submit($this->w->employee);
    World::engine()->reject($instance->steps[0], World::user($this->w->manager), 'No');

    $this->travelTo('2026-12-30 10:00:00');
    $this->artisan('workflow:process-deadlines')->expectsOutput('Reminded: 0, escalated: 0.');
});

it('reroutes pending steps of a manager absent today without a delegate (R19)', function () {
    Event::fake([StepActivated::class]);
    $instance = World::submit($this->w->employee);
    $absence = FakeAbsence::install();

    $this->artisan('workflow:reroute-absent')->expectsOutput('Rerouted: 0.');

    $absence->absent = [$this->w->manager->id];
    $this->travelTo('2026-11-20 00:05:00');
    $this->artisan('workflow:reroute-absent')->expectsOutput('Rerouted: 1.');

    $step = managerStep($instance);
    expect($step->assigned_employee_id)->toBe($this->w->topManager->id)
        ->and($step->escalation_level)->toBe(0)
        ->and($instance->events()->where('type', 'rerouted')->sole()->from_employee_id)->toBe($this->w->manager->id);
    Event::assertDispatched(StepActivated::class, fn (StepActivated $e) => $e->stepId === $step->id);
});

it('keeps the step with an absent manager who has a delegate', function () {
    $instance = World::submit($this->w->employee);
    FakeAbsence::install()->absent = [$this->w->manager->id];
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => World::employee($this->w->it)->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-30',
    ]);

    $this->artisan('workflow:reroute-absent')->expectsOutput('Rerouted: 0.');
    expect(managerStep($instance)->assigned_employee_id)->toBe($this->w->manager->id);
});
