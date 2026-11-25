<?php

declare(strict_types=1);

/*
 * SECURITY PROBES (owner decision V29 (5), FULL-tier review, security review, 2026-11-24). Bypass attempts against the
 * V29 change. Decision text: V29Support.php.
 *  P1  a chain step left with the role ceo / deputy_ceo (saved before V29 refused them) still routes a NEW request
 *      to the CEO / the Deputy;
 *  P2  an in-flight instance whose LATER (waiting) step is a ceo / deputy_ceo snapshot: workflow:reroute-v29 only
 *      touches pending steps, so the step reaches the CEO / the Deputy when it activates;
 *  P3  the CEO or the Deputy as the manager of the requester's own department gets the manager step;
 *  P5  a pending manager step whose manager is then given the Deputy (or CEO) seat stays theirs to decide (L-V29d);
 *  P4  guards: a delegate who becomes CEO / Deputy later stops deciding; the Deputy keeps the legitimate HR-own
 *      fallback step through workflow:reroute-v29.
 * P1–P3 and P5 fixed and untagged (L-V29a/b/c/d accepted 2026-11-24). Untagged probes are guards that hold.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\Delegation;

require_once __DIR__.'/V29Support.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = v29World();
});

/** True when neither the CEO nor the Deputy can decide any open step of the request, and HR (or the manager) can go on. */
function v29ExecutivesNeverDecideAny(string $id, stdClass $w): bool
{
    foreach (v29Steps($id) as $step) {
        if ($step->status !== 'pending') {
            continue;
        }
        if (! v29NeverDecides($w->ceo, $step) || ! v29NeverDecides($w->deputy, $step)) {
            return false;
        }
    }

    return true;
}

/** Walks the request: the manager, then HR (hr member) approve whatever is pending; stops at the first step they cannot take. */
function v29Walk(string $id, stdClass $w): void
{
    for ($i = 0; $i < 5; $i++) {
        $step = v29Pending($id);
        if ($step === null) {
            return;
        }
        if (! v29ExecutivesNeverDecideAny($id, $w)) {
            return;
        }
        $actor = $step->assigned_employee_id === $w->manager->employee_id ? $w->manager : $w->hr;
        if (v29Act($actor, $step->id)->status() !== 200) {
            return;
        }
    }
}

it('P1: a chain step left with the role ceo / deputy_ceo never routes a new request to the CEO or the Deputy', function (string $role) {
    $chain = ApprovalChain::query()->where('request_type', 'administrative_need')->sole();
    $position = (int) DB::table('approval_chain_steps')->where('approval_chain_id', $chain->id)->max('position') + 1;
    DB::table('approval_chain_steps')->insert(array_filter([
        'id' => (string) Str::uuid(), 'approval_chain_id' => $chain->id, 'position' => $position, 'approver_kind' => 'role',
        'approver_role' => $role, 'label_ar' => 'قديم', 'created_at' => now(), 'updated_at' => now(),
    ]));
    $id = v29Submit($this->w->employee, 'administrative_need');
    v29Walk($id, $this->w);
    expect(v29ExecutivesNeverDecideAny($id, $this->w))->toBeTrue("P1 {$role}: a legacy {$role} chain step gives the executive a step")
        ->and(array_values(array_intersect(v29Assignees($id), ['role:ceo', 'role:deputy_ceo', $this->w->ceo->employee_id, $this->w->deputy->employee_id])))
        ->toBe([], "P1 {$role}: a step was assigned to the CEO / the Deputy");
})->with(['ceo', 'deputy_ceo']);

it('P2: a waiting ceo / deputy_ceo step of an in-flight instance never reaches the CEO or the Deputy after workflow:reroute-v29', function (string $role) {
    $id = v29Submit($this->w->employee, 'memo');
    $steps = v29Steps($id);
    $last = end($steps);
    expect($last->status)->toBe('waiting', 'setup: the last step is not waiting');
    DB::table('approval_instance_steps')->where('id', $last->id)->update(['approver_kind' => 'role', 'approver_role' => $role]);
    expect(Artisan::call('workflow:reroute-v29'))->toBe(0);
    v29Walk($id, $this->w);
    expect(v29ExecutivesNeverDecideAny($id, $this->w))->toBeTrue("P2 {$role}: the waiting {$role} snapshot reached the executive")
        ->and(array_values(array_intersect(v29Assignees($id), ['role:ceo', 'role:deputy_ceo', $this->w->ceo->employee_id, $this->w->deputy->employee_id])))
        ->toBe([], "P2 {$role}: a step was assigned to the CEO / the Deputy");
})->with(['ceo', 'deputy_ceo']);

it('P3: the CEO or the Deputy as the manager of the requester\'s own department never gets the manager step', function (string $who) {
    $dept = Department::factory()->create(['manager_employee_id' => $this->w->{$who}->employee_id]);
    $worker = moveUserToDepartment(userWithRoleList(), $dept);
    $id = v29Submit($worker, 'leave');
    $first = v29Pending($id);
    expect($first?->assigned_employee_id ?? null)->not->toBe($this->w->{$who}->employee_id, "P3 {$who}: the executive manager got the step")
        ->and(v29NeverDecides($this->w->{$who}, $first))->toBeTrue("P3 {$who}: the executive manager decides")
        ->and($first?->assigned_role ?? null)->toBe('hr', "P3 {$who}: the request does not go to HR");
})->with(['ceo', 'deputy']);

it('P4 guard: a delegate who becomes the Deputy afterwards stops deciding the delegated step', function () {
    Delegation::factory()->create(['delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $this->w->colleague->employee_id]);
    $id = v29Submit($this->w->employee, 'memo');
    $step = v29Pending($id);
    $this->w->deputy->removeRole(Role::DeputyCeo->value); // one Deputy seat
    $this->w->colleague->assignRole(Role::DeputyCeo->value);
    expect(v29NeverDecides($this->w->colleague, $step))->toBeTrue('P4: a delegate promoted to Deputy still decides');
});

it('P4 guard: workflow:reroute-v29 leaves the Deputy on an HR member\'s own request when no other HR member is available', function () {
    $this->w->hr->forceFill(['is_active' => false])->save();
    $id = v29Submit($this->w->admin, 'administrative_need');
    $before = v29Pending($id);
    expect($before?->assigned_role ?? null)->toBe('deputy_ceo', 'setup: the HR-own fallback is not the Deputy');
    $events = DB::table('approval_events')->count();
    Artisan::call('workflow:reroute-v29');
    expect(v29Pending($id)?->assigned_role ?? null)->toBe('deputy_ceo')
        ->and(DB::table('approval_events')->count())->toBe($events);
});

it('P5: a pending manager step whose manager is then given the Deputy seat is no longer theirs to decide', function () {
    $id = v29Submit($this->w->employee, 'leave');
    $step = v29Pending($id);
    expect($step?->assigned_employee_id)->toBe($this->w->manager->employee_id, 'setup: the IT manager does not hold the step');
    $this->w->deputy->removeRole(Role::DeputyCeo->value); // one Deputy seat
    $this->w->manager->assignRole(Role::DeputyCeo->value);
    Artisan::call('workflow:reroute-v29');
    $now = v29Pending($id);
    expect(v29NeverDecides($this->w->manager, $now))->toBeTrue('P5: the manager promoted to Deputy still decides the manager step')
        ->and($now?->assigned_role ?? null)->toBe('hr', 'P5: the step did not move to HR');
});

it('P5b guard: the Deputy seat granted on the server (identity:grant-role) moves the pending manager step to HR without any reroute command', function () {
    $id = v29Submit($this->w->employee, 'leave');
    $step = v29Pending($id);
    Artisan::call('identity:revoke-role', ['email' => $this->w->deputy->email, 'role' => Role::DeputyCeo->value]); // one Deputy seat
    $code = Artisan::call('identity:grant-role', ['email' => $this->w->manager->email, 'role' => Role::DeputyCeo->value]);
    expect($code)->toBe(0, 'setup: identity:grant-role failed: '.Artisan::output())
        ->and($this->w->manager->fresh()->hasRole(Role::DeputyCeo->value))->toBeTrue('setup: the seat was not granted');
    $now = v29Pending($id);
    // Moved to HR, or skipped (no_department_manager) so the HR step is now pending: both are V29.
    expect($now?->assigned_role ?? null)->toBe('hr', 'P5b: the request did not move to HR on the seat grant')
        ->and(v29NeverDecides($this->w->manager, $step))->toBeTrue('P5b: the new Deputy still decides the old manager step')
        ->and(v29NeverDecides($this->w->manager, $now))->toBeTrue('P5b: the new Deputy still decides');
});
