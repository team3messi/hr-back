<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-26 / P-B14). Target: tests/Security/Workflow/.
 * Fix: Workflow/Services/ApproverResolver.php:66 lastResortRole(+Deputy, submitter excluded), :166 submitterExclusions,
 * :178 exclusionsFor always starts from the submitter; ApprovalEngine.php:449 / :576; StepAuthority.php:33 applies them.
 * Scenarios:
 *  1. The submitter is the assigned manager's DELEGATE (submitted on behalf, not the requester's manager, so the manager
 *     step is kept): acting as delegate must still be refused. SAFE: AuthorizationException; the manager decides.
 *  2. The only HR member (not a manager) submits on behalf; no active CEO; a Deputy exists. After the manager approves,
 *     the HR step must not be decidable by the submitter and must reach the Deputy. SAFE: HR approve() throws, Deputy ok.
 *  3. Same, but no Deputy either: the submission-time prediction (ApprovalEngine::ensureEveryStepHasAnApprover :561)
 *     excludes the submitter ONLY when it is the on-behalf MANAGER, so the request is accepted and its HR step later
 *     lands on role hr (lastResort fallback :456, 'no_eligible_approver') = the submitter alone: a stranded step.
 *     SAFE (owner: "never back to the submitter"): either the submission is refused (ValidationException) or the pending
 *     step is NOT assigned to a role whose only active holder is the submitter. Info-level (no self-approval possible).
 */

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\TestRequest;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    $this->w = World::build();
    TestRequest::$type = RequestType::Leave; // chain: manager → hr
});

function g26bPending(ApprovalInstance $instance): ApprovalInstanceStep
{
    return ApprovalInstanceStep::query()->where('approval_instance_id', $instance->id)->where('status', StepStatus::Pending)->sole();
}

it('G-26 bypass: the manager\'s delegate who submitted on behalf cannot decide the manager step as delegate', function () {
    $delegate = World::employee($this->w->it);
    Delegation::query()->create(['delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $delegate->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-30', 'reason' => 'Travel', 'created_by_user_id' => $this->w->hr->id]);
    $submitter = World::user($delegate);

    $instance = World::submit($this->w->employee, $submitter);
    $step = g26bPending($instance);
    expect($step->assigned_employee_id)->toBe($this->w->manager->id);

    expect(fn () => World::engine()->approve($step, $submitter->refresh()))->toThrow(AuthorizationException::class);
    expect(World::engine()->approve(g26bPending($instance->refresh()), World::user($this->w->manager))->steps()->where('status', StepStatus::Approved)->count())->toBe(1);
});

it('G-26 bypass: the only HR member who submitted on behalf never decides; the step reaches the Deputy', function () {
    $this->w->admin->update(['is_active' => false]);
    $this->w->ceo->update(['is_active' => false]);
    $deputy = World::user(World::employee($this->w->hrd, ['deputy_ceo']));

    $instance = World::submit($this->w->employee, $this->w->hr);
    World::engine()->approve(g26bPending($instance), World::user($this->w->manager));

    $hrStep = g26bPending($instance->refresh());
    expect(fn () => World::engine()->approve($hrStep, $this->w->hr->refresh()))->toThrow(AuthorizationException::class);
    expect(World::engine()->approve(g26bPending($instance->refresh()), $deputy->refresh())->status->value)->toBe('approved');
});

// (The 'stranded step' probe was removed: lead decision 2026-11-22, an accepted residual consistent with V20 vacancies:
//  the step stays pending, never the submitter. See SECURITY_AUDIT.md §9.12.)
