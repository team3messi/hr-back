<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\Settings;
use Modules\Workflow\Actions\RerouteIneligibleApprovers;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalEvent;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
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
        // OPS: top-level department without a manager; ONE active HR user ($admin); the CEO exists at submission.
        $this->w->hr->update(['is_active' => false]);
        $this->ops = Department::factory()->create(['code' => 'OPS']);
        $this->opsEmployee = World::employee($this->ops);
    });

    it('skips the manager step of a department without a manager; the only HR user decides (V29)', function () {
        $instance = World::submit($this->opsEmployee);

        expect(stepOf($instance, 1)->status->value)->toBe('skipped')
            ->and(stepOf($instance, 1)->skip_reason)->toBe('no_department_manager')
            ->and(stepOf($instance, 2)->assigned_role)->toBe('hr');

        Sanctum::actingAs($this->w->admin);
        $this->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonPath('data.0.step.id', stepOf($instance, 2)->id);
        expect(World::engine()->approve(stepOf($instance, 2), $this->w->admin)->status->value)->toBe('approved');
    });

    it('never falls back to the CEO: with no HR user left the step goes to the Deputy CEO (V29)', function () {
        $deputy = World::user(World::employee($this->ops, ['deputy_ceo']));
        $instance = World::submit($this->opsEmployee);
        $this->w->admin->update(['is_active' => false]);

        expect(fn () => World::engine()->approve(stepOf($instance, 2), $this->w->ceo))->toThrow(AuthorizationException::class);

        // An E1 re-resolution happens at activation; a fresh request shows the fallback.
        $second = World::submit(World::employee($this->ops));
        expect(stepOf($second, 2)->assigned_role)->toBe('deputy_ceo')
            ->and(World::engine()->approve(stepOf($second, 2), $deputy)->status->value)->toBe('approved');
    });

    it('still never lets the requester decide its own request (D3)', function () {
        $instance = World::submit($this->opsEmployee);

        expect(fn () => World::engine()->approve(stepOf($instance, 2), World::user($this->opsEmployee)))
            ->toThrow(AuthorizationException::class)
            ->and(World::engine()->approve(stepOf($instance, 2), $this->w->admin)->status->value)->toBe('approved');
    });

    it('V44: approves an HR member\'s own request at once, with nobody else asked', function () {
        $hrEmployee = World::employee($this->ops, ['hr']);
        $instance = World::submit($hrEmployee);

        expect($instance->status->value)->toBe('approved')
            ->and(stepOf($instance, 1)->status->value)->toBe('skipped')
            ->and(stepOf($instance, 1)->skip_reason)->toBe('hr_auto_approved')
            ->and(stepOf($instance, 2)->status->value)->toBe('approved')
            ->and(stepOf($instance, 2)->decided_by_user_id)->toBe(World::user($hrEmployee)->id);
    });

    it('assigns HR and reports it when even the last resort finds nobody', function () {
        Exceptions::fake();
        $instance = World::submit($this->w->employee); // step 1 → IT manager

        // Every possible approver becomes unusable, then the daily run re-resolves the step.
        foreach ([World::user($this->w->manager), World::user($this->w->topManager), $this->w->admin, $this->w->ceo] as $user) {
            $user->update(['is_active' => false]);
        }
        expect(app(RerouteIneligibleApprovers::class)->handle()['rerouted'])->toBe(1);

        // V29: no own-department manager left → step 1 skipped; nobody for the HR step → HR anyway, reported.
        $step = stepOf($instance, 2);
        expect(stepOf($instance, 1)->status->value)->toBe('skipped')
            ->and($step->assigned_employee_id)->toBeNull()
            ->and($step->assigned_role)->toBe('hr')
            ->and(ApprovalEvent::query()->where('approval_instance_step_id', $step->id)->where('type', 'assigned')->get()->last()->meta)
            ->toEqual(['role' => 'hr', 'reason' => 'no_eligible_approver']);
        Exceptions::assertReported(LogicException::class);
    });

    it('refuses the submission (422) only when not even the last resort has anyone but the requester', function () {
        // V44: an HR requester is approved at once, so the requester here is the only HR-less case left.
        $requester = World::employee($this->ops);
        User::query()->role('hr')->get()->each->delete();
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

        // V29: never the parent manager: the step is skipped and HR decides.
        expect(stepOf($instance, 1)->skip_reason)->toBe('no_department_manager')
            ->and(stepOf($instance, 2)->assigned_role)->toBe('hr')
            ->and(ApprovalEvent::query()->where('type', 'skipped')->sole()->meta)->toMatchArray(['reroute_reason' => 'assignee_unusable']);
    });

    it('moves the step of a manager whose account was disabled in the daily run', function () {
        $instance = World::submit($this->w->employee);
        World::user($this->w->manager)->update(['is_active' => false]);

        expect(app(RerouteIneligibleApprovers::class)->handle()['rerouted'])->toBe(1);
        expect(stepOf($instance, 1)->skip_reason)->toBe('no_department_manager')
            ->and(stepOf($instance, 2)->assigned_role)->toBe('hr');
    });

    it('does not re-route an escalated step: it already belongs to HR (V29)', function () {
        $instance = World::submit($this->w->employee);
        $this->travelTo('2026-11-23 10:00:00');
        $this->artisan('workflow:process-deadlines'); // escalated to HR

        World::user($this->w->manager)->update(['is_active' => false]);
        expect(app(RerouteIneligibleApprovers::class)->handle()['rerouted'])->toBe(0);

        $step = stepOf($instance, 1);
        expect($step->assigned_employee_id)->toBeNull()->and($step->assigned_role)->toBe('hr');
    });

    it('leaves eligible assignees alone', function () {
        World::submit($this->w->employee);

        expect(app(RerouteIneligibleApprovers::class)->handle()['rerouted'])->toBe(0);
        expect(ApprovalEvent::query()->where('type', 'rerouted')->exists())->toBeFalse();
    });
});

describe('#3 robustness of the scheduled runs', function () {
    it('keeps going when one step fails while re-resolving, and reports it', function () {
        Exceptions::fake();
        $first = World::submit($this->w->employee);
        $otherDept = Department::factory()->create();
        $otherManager = World::employee($otherDept);
        $otherDept->update(['manager_employee_id' => $otherManager->id]);
        $second = World::submit(World::employee($otherDept));

        // The other manager's account is disabled (their step is skipped, HR decides); looking at the IT manager's step fails.
        World::user($otherManager)->update(['is_active' => false]);
        $broken = $this->w->manager->id;
        Employee::retrieved(function (Employee $employee) use ($broken): void {
            if ($employee->id === $broken && app()->bound('test.reroute.armed')) {
                throw new RuntimeException('lookup failed');
            }
        });
        app()->instance('test.reroute.armed', true);

        $result = app(RerouteIneligibleApprovers::class)->handle();
        app()->forgetInstance('test.reroute.armed');

        expect($result)->toBe(['rerouted' => 1, 'failed' => 1])
            ->and(stepOf($second, 2)->assigned_role)->toBe('hr')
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

it('#5 answers before validating the body for someone who may not decide (404: the test request is hidden, A.18)', function () {
    $instance = World::submit($this->w->employee);
    Sanctum::actingAs($this->w->hr);

    $this->postJson("/api/v1/approval-steps/{$instance->steps[0]->id}/reject", [])->assertNotFound();
});

describe('#6 chain step rules', function () {
    beforeEach(fn () => Sanctum::actingAs($this->w->admin));

    it('accepts only hr as a step role (V29: never ceo / deputy_ceo)', function (string $role, int $status) {
        $chain = ApprovalChain::query()->where('request_type', 'leave')->sole();

        $this->putJson("/api/v1/approval-chains/{$chain->id}/steps", ['steps' => [
            ['approver_kind' => 'role', 'approver_role' => $role, 'label_ar' => 'x'],
        ]])->assertStatus($status);
    })->with([
        ['hr', 200], ['ceo', 422], ['deputy_ceo', 422],
        ['administration', 422], ['system_admin', 422], ['storekeeper', 422], ['employee', 422],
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
