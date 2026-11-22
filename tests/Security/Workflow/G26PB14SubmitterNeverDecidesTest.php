<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, §7 Low items). Target: tests/Security/Workflow/.
 * G-26: when a step falls to last resort, the earlier-approver exclusion is dropped, so a manager who also holds hr can
 * approve the HR step of a request they submitted on someone's behalf (no other HR user, no CEO).
 * P-B14: the submitter is excluded only when their manager step was skipped (`submitted_on_behalf`); with a chain whose
 * manager step is missing or is decided by someone else, an HR member who submitted on behalf decides the HR step.
 * Current code: Workflow/Services/ApproverResolver.php exclusionsForStep() returns an EMPTY Exclusions for a last-resort
 * step, and exclusionsFor() adds submitted_by_user_id only for a skipped `submitted_on_behalf` step.
 * SAFE BEHAVIOUR (SECURITY_AUDIT.md §6.1 P-B14): "submitted_by_user_id is always excluded from the steps" — including a
 * last-resort step. Observable: ApprovalEngine::approve() by the submitter throws AuthorizationException (as for the
 * requester, D3). G-26 edge (owner, DECIDED): nobody left → the step escalates up (never the submitter; not refused).
 * Tagged tests FAIL today (the submitter's approve() succeeds); the guard passes.
 */

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Tests\Feature\Workflow\Support\TestRequest;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    $this->w = World::build();
    TestRequest::$type = RequestType::Leave; // chain: manager → hr
});

function g26PendingStep(ApprovalInstance $instance): ApprovalInstanceStep
{
    return ApprovalInstanceStep::query()->where('approval_instance_id', $instance->id)->where('status', StepStatus::Pending)->sole();
}

it('G-26: a manager holding hr who submitted on behalf cannot decide the last-resort HR step; it escalates to the Deputy CEO', function () {
    // Owner decision (G-26 edge): when excluding the submitter leaves nobody at a step, the step escalates up (next level;
    // at the top HR; if HR is the submitter, another HR member, else the CEO / Deputy); never back to the submitter, and
    // the submission is NOT refused.
    $submitter = World::user($this->w->manager);
    $submitter->assignRole('hr');
    foreach ([$this->w->hr, $this->w->admin, $this->w->ceo] as $other) {
        $other->update(['is_active' => false]); // no other HR user, no active CEO
    }
    $deputy = World::user(World::employee($this->w->hrd, ['deputy_ceo']));

    $instance = World::submit($this->w->employee, $submitter->refresh()); // must not throw (escalates instead)

    $step = g26PendingStep($instance);
    expect(fn () => World::engine()->approve($step, $submitter->refresh()))->toThrow(AuthorizationException::class);
    expect(World::engine()->approve(g26PendingStep($instance->refresh()), $deputy->refresh())->status->value)->toBe('approved');
});

it('P-B14: an HR member who submitted on behalf cannot decide the HR step after the manager approved', function () {
    $instance = World::submit($this->w->employee, $this->w->hr); // HR is not the manager: the manager step is kept
    World::engine()->approve(g26PendingStep($instance), World::user($this->w->manager));

    $hrStep = g26PendingStep($instance->refresh());
    expect($hrStep->assigned_role)->toBe('hr');
    expect(fn () => World::engine()->approve($hrStep, $this->w->hr))
        ->toThrow(AuthorizationException::class);
});

it('P-B14 guard: another HR member decides the HR step of a request HR submitted on behalf', function () {
    $instance = World::submit($this->w->employee, $this->w->hr);
    World::engine()->approve(g26PendingStep($instance), World::user($this->w->manager));

    expect(World::engine()->approve(g26PendingStep($instance->refresh()), $this->w->admin)->status->value)->toBe('approved');
});
