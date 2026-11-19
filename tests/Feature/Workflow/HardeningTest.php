<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;
use Modules\Workflow\Contracts\AbsenceChecker;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Tests\Feature\Workflow\Support\FakeAbsence;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    $this->w = World::build();
});

function stepOf(ApprovalInstance $instance, int $position): ApprovalInstanceStep
{
    return ApprovalInstanceStep::query()->where('approval_instance_id', $instance->id)->where('position', $position)->sole();
}

describe('#1 last resort: nobody is ever stranded', function () {
    beforeEach(function () {
        // OPS: top-level department without a manager; one Administration user; the CEO exists at submission.
        $this->ops = Department::factory()->create(['code' => 'OPS']);
        $this->opsEmployee = World::employee($this->ops);
    });

    it('gives the next step to the same Administration user when nobody else is left (meta no_other_approver)', function () {
        $this->w->ceo->delete(); // one Administration user, no CEO

        $instance = World::submit($this->opsEmployee); // accepted: step 1 → administration (no manager up the tree)
        expect(stepOf($instance, 1)->assigned_role)->toBe('administration');

        World::engine()->approve(stepOf($instance, 1), $this->w->admin);
        $step2 = stepOf($instance, 2);

        expect($step2->status->value)->toBe('pending')
            ->and($step2->assigned_role)->toBe('administration')
            ->and(ApprovalEvent::query()->where('approval_instance_step_id', $step2->id)->where('type', 'assigned')->sole()->meta)
            ->toEqual(['role' => 'administration', 'reason' => 'no_other_approver']);

        // The same admin may decide it (E1 relaxed), sees it in the inbox, and the request completes.
        Sanctum::actingAs($this->w->admin);
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonPath('data.0.step.id', $step2->id);
        expect(World::engine()->approve($step2, $this->w->admin)->status->value)->toBe('approved');
    });

    it('prefers the CEO (E1 kept) over relaxing when the CEO exists', function () {
        $instance = World::submit($this->opsEmployee);
        World::engine()->approve(stepOf($instance, 1), $this->w->admin);

        expect(stepOf($instance, 2)->assigned_role)->toBe('ceo');
    });

    it('still never lets the requester decide a last-resort step (D3)', function () {
        $this->opsEmployee = World::employee($this->ops, ['administration']);
        $instance = World::submit($this->opsEmployee);
        $this->w->ceo->update(['is_active' => false]);

        World::engine()->approve(stepOf($instance, 1), $this->w->admin);

        expect(fn () => World::engine()->approve(stepOf($instance, 2), World::user($this->opsEmployee)))
            ->toThrow(AuthorizationException::class);
    });

    it('assigns Administration and reports it when even the last resort finds nobody', function () {
        Exceptions::fake();
        $instance = World::submit($this->w->employee); // step 1 → IT manager

        // Every possible approver becomes unusable, then the daily run re-resolves the step.
        foreach ([World::user($this->w->manager), World::user($this->w->topManager), $this->w->admin, $this->w->ceo] as $user) {
            $user->update(['is_active' => false]);
        }
        $this->artisan('workflow:reroute-absent')->expectsOutput('Rerouted: 1.')->assertSuccessful();

        $step = stepOf($instance, 1);
        expect($step->assigned_employee_id)->toBeNull()
            ->and($step->assigned_role)->toBe('administration')
            ->and(ApprovalEvent::query()->where('approval_instance_step_id', $step->id)->where('type', 'assigned')->get()->last()->meta)
            ->toEqual(['role' => 'administration', 'reason' => 'no_eligible_approver']);
        Exceptions::assertReported(LogicException::class);
    });

    it('refuses the submission (422) only when not even the last resort has anyone but the requester', function () {
        $requester = World::employee($this->ops, ['administration']);
        $this->w->admin->delete();
        $this->w->ceo->delete();

        expect(fn () => World::submit($requester))
            ->toThrow(ValidationException::class, __('workflow.no_eligible_approver'));
    });
});

describe('#2 re-resolving a step whose manager can no longer decide it', function () {
    it('moves the step to the new manager as soon as the department manager changes', function () {
        $instance = World::submit($this->w->employee);
        $newManager = World::employee($this->w->it);

        $this->w->it->update(['manager_employee_id' => $newManager->id]);

        $step = stepOf($instance, 1);
        expect($step->assigned_employee_id)->toBe($newManager->id)
            ->and(ApprovalEvent::query()->where('type', 'rerouted')->sole()->meta)->toMatchArray(['reroute_reason' => 'no_longer_manager']);
    });

    it('refuses the old manager even before the step is moved', function () {
        $instance = World::submit($this->w->employee);
        DB::table('departments')->where('id', $this->w->it->id)->update(['manager_employee_id' => null]); // no model event

        expect(fn () => World::engine()->approve(stepOf($instance, 1), World::user($this->w->manager)))
            ->toThrow(AuthorizationException::class);
    });

    it('moves the steps of a terminated manager right away', function () {
        $instance = World::submit($this->w->employee);
        $this->w->manager->update(['status' => 'terminated', 'terminated_at' => '2026-11-19']);

        event(new EmployeeTerminated($this->w->manager->id, '2026-11-19'));

        expect(stepOf($instance, 1)->assigned_employee_id)->toBe($this->w->topManager->id)
            ->and(ApprovalEvent::query()->where('type', 'rerouted')->sole()->meta)->toMatchArray(['reroute_reason' => 'assignee_unusable']);
    });

    it('moves the step of a manager whose account was disabled in the daily run', function () {
        $instance = World::submit($this->w->employee);
        World::user($this->w->manager)->update(['is_active' => false]);

        $this->artisan('workflow:reroute-absent')->expectsOutput('Rerouted: 1.')->assertSuccessful();
        expect(stepOf($instance, 1)->assigned_employee_id)->toBe($this->w->topManager->id);
    });

    it('does not move a step back to a manager it was escalated away from', function () {
        $instance = World::submit($this->w->employee);
        $this->travelTo('2026-11-23 10:00:00');
        $this->artisan('workflow:process-deadlines'); // escalated to the top manager

        FakeAbsence::install()->absent = [$this->w->topManager->id];
        $this->artisan('workflow:reroute-absent')->expectsOutput('Rerouted: 1.');

        $step = stepOf($instance, 1);
        expect($step->assigned_employee_id)->toBeNull()->and($step->assigned_role)->toBe('administration');
    });

    it('leaves eligible assignees alone', function () {
        World::submit($this->w->employee);

        $this->artisan('workflow:reroute-absent')->expectsOutput('Rerouted: 0.');
        expect(ApprovalEvent::query()->where('type', 'rerouted')->exists())->toBeFalse();
    });
});

describe('#3 robustness of the scheduled runs', function () {
    it('keeps going when one step fails, reports it and exits with failure', function () {
        Exceptions::fake();
        $first = World::submit($this->w->employee);
        $otherDept = Department::factory()->create();
        $otherManager = World::employee($otherDept);
        $otherDept->update(['manager_employee_id' => $otherManager->id]);
        $second = World::submit(World::employee($otherDept));

        app()->instance(AbsenceChecker::class, new class($this->w->manager->id, $otherManager->id) implements AbsenceChecker
        {
            public function __construct(private string $broken, private string $absent) {}

            public function isAbsentOn(Employee $employee, CarbonInterface $date): bool
            {
                if ($employee->id === $this->broken) {
                    throw new RuntimeException('absence lookup failed');
                }

                return $employee->id === $this->absent;
            }
        });

        $this->artisan('workflow:reroute-absent')
            ->expectsOutput('Rerouted: 1.')
            ->expectsOutput('Failed: 1 (reported).')
            ->assertFailed();

        expect(stepOf($second, 1)->assigned_role)->toBe('administration')
            ->and(stepOf($first, 1)->assigned_employee_id)->toBe($this->w->manager->id);
        Exceptions::assertReported(RuntimeException::class);
    });

    it('leaves the deadlines empty (and reports it) when the calendar has no working day', function () {
        Exceptions::fake();
        app(Settings::class)->set('weekend_days', [0, 1, 2, 3, 4, 5, 6]);

        $step = World::submit($this->w->employee)->steps[0];

        expect($step->remind_at)->toBeNull()->and($step->escalate_at)->toBeNull()->and($step->status->value)->toBe('pending');
        Exceptions::assertReported(NoWorkingDayFound::class);
    });
});

it('#5 answers 403 before validating the body for someone who may not decide', function () {
    $instance = World::submit($this->w->employee);
    Sanctum::actingAs($this->w->hr);

    $this->postJson("/api/v1/approval-steps/{$instance->steps[0]->id}/reject", [])->assertForbidden();
});

describe('#6 chain step rules', function () {
    beforeEach(fn () => Sanctum::actingAs($this->w->admin));

    it('accepts only hr, administration, ceo and deputy_ceo as step roles', function (string $role, int $status) {
        $chain = ApprovalChain::query()->where('request_type', 'leave')->sole();

        $this->putJson("/api/v1/approval-chains/{$chain->id}/steps", ['steps' => [
            ['approver_kind' => 'role', 'approver_role' => $role, 'label_ar' => 'x'],
        ]])->assertStatus($status);
    })->with([
        ['hr', 200], ['administration', 200], ['ceo', 200], ['deputy_ceo', 200],
        ['auditor', 422], ['system_admin', 422], ['owner', 422], ['employee', 422],
    ]);

    it('requires the escalation to come after the reminder', function (int $remind, int $escalate, int $status) {
        $chain = ApprovalChain::query()->where('request_type', 'leave')->sole();

        $response = $this->putJson("/api/v1/approval-chains/{$chain->id}/steps", ['steps' => [
            ['approver_kind' => 'department_manager', 'label_ar' => 'x', 'reminder_after_working_days' => $remind, 'escalate_after_working_days' => $escalate],
        ]])->assertStatus($status);

        if ($status === 422) {
            $response->assertJsonValidationErrors('steps.0.escalate_after_working_days');
        }
    })->with([[2, 3, 200], [3, 3, 422], [4, 3, 422]]);
});
