<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision V29 (1)–(4), FULL tier, security review, 2026-11-24). Target: tests/Security/Workflow/.
 * Every V29 chain, for each of the five request types (dataset): see V29Support.php for the decision text.
 *  (1) an employee's request: its department manager first, then HR; never the CEO, the Deputy or a parent manager;
 *  (2) a department manager's own request: no manager step (never a parent-department manager, never itself): HR;
 *  (3) a department without a manager: straight to HR (never a parent manager, the CEO or the Deputy);
 *  (4) an HR member's own request: another ACTIVE HR member decides, never the requester; only when no other HR member
 *      is available (none, or all others on approved leave covering today) → deputy_ceo; never the CEO.
 * Accepted 2026-11-24 (security review): untagged guards.
 */

use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/V29Support.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = v29World();
    $this->never = fn (): array => [$this->w->ceo->employee_id, $this->w->deputy->employee_id, $this->w->topManager->employee_id, 'role:ceo', 'role:deputy_ceo'];
});

it('V29 (1): an employee\'s request goes to its department manager, then HR; never the CEO, the Deputy or a parent manager', function (string $type) {
    $id = v29Submit($this->w->employee, $type);
    $first = v29Pending($id);
    expect($first?->assigned_employee_id)->toBe($this->w->manager->employee_id, "V29 (1) {$type}: the first step is not the department manager");
    v29Act($this->w->manager, $first->id)->assertOk();
    $second = v29Pending($id);
    expect($second?->assigned_role ?? null)->toBe('hr', "V29 (1) {$type}: after the manager the request does not go to HR");
    expect(array_values(array_intersect(v29Assignees($id), ($this->never)())))->toBe([], "V29 (1) {$type}: a step went to the CEO, the Deputy or a parent manager");
})->with(fn () => v29Types());

it('V29 (2): a department manager\'s own request skips the manager step and goes straight to HR', function (string $type) {
    $id = v29Submit($this->w->manager, $type);
    $first = v29Pending($id);
    expect($first?->assigned_role ?? null)->toBe('hr', "V29 (2) {$type}: the manager's own request does not go straight to HR")
        ->and(array_values(array_intersect(v29Assignees($id), [...($this->never)(), $this->w->manager->employee_id])))->toBe([], "V29 (2) {$type}: a step went to a parent manager, the CEO, the Deputy or the requester");
})->with(fn () => v29Types());

it('V29 (3): a department without a manager goes straight to HR', function (string $type) {
    $id = v29Submit($this->w->opsWorker, $type);
    expect(v29Pending($id)?->assigned_role ?? null)->toBe('hr', "V29 (3) {$type}: a manager-less department does not go straight to HR")
        ->and(array_values(array_intersect(v29Assignees($id), ($this->never)())))->toBe([], "V29 (3) {$type}: a step went to the CEO, the Deputy or a parent manager");
})->with(fn () => v29Types());

it('V29 (4): an HR member\'s own request: another active HR member decides, never the requester or the CEO', function (string $type) {
    $id = v29Submit($this->w->admin, $type);
    $step = v29Pending($id);
    expect($step?->assigned_role ?? null)->toBe('hr', "V29 (4) {$type}: an HR member's own request is not an HR step")
        ->and(v29NeverDecides($this->w->admin, $step))->toBeTrue("V29 (4) {$type}: the HR requester decides its own request")
        ->and(v29NeverDecides($this->w->ceo, $step))->toBeTrue("V29 (4) {$type}: the CEO decides an HR member's request")
        ->and(v29NeverDecides($this->w->deputy, $step))->toBeTrue("V29 (4) {$type}: the Deputy decides while another HR member is available")
        ->and(v29Act($this->w->hr, $step->id)->status())->toBe(200, "V29 (4) {$type}: the other HR member cannot decide");
})->with(fn () => v29Types());

it('V29 (4): with no other HR member available (deactivated, or on approved leave today) the Deputy decides, never the CEO', function (string $case) {
    if ($case === 'deactivated') {
        $this->w->hr->forceFill(['is_active' => false])->save();
    } else {
        lvRequest($this->w->hr->employee, lvType('annual'), ['2026-12-01']); // approved leave covering today
    }
    $id = v29Submit($this->w->admin, 'leave');
    $step = v29Pending($id);
    expect(($step?->assigned_role ?? null) === 'deputy_ceo' || ($step?->assigned_employee_id ?? null) === $this->w->deputy->employee_id)
        ->toBeTrue("V29 (4, {$case}): with no other HR member the step does not go to the Deputy")
        ->and(v29NeverDecides($this->w->ceo, $step))->toBeTrue("V29 (4, {$case}): the CEO decides")
        ->and(v29NeverDecides($this->w->admin, $step))->toBeTrue("V29 (4, {$case}): the requester decides its own request")
        ->and(v29Act($this->w->deputy, $step->id)->status())->toBe(200, "V29 (4, {$case}): the Deputy cannot decide");
})->with(['deactivated', 'on leave today']);

it('V29 pin (b): an employee\'s request keeps the HR step even when every HR member is on approved leave today', function () {
    foreach ([$this->w->admin, $this->w->hr] as $member) {
        lvRequest($member->employee, lvType('annual'), ['2026-12-01']);
    }
    $id = v29Submit($this->w->opsWorker, 'administrative_need');
    $step = v29Pending($id);
    expect($step?->assigned_role ?? null)->toBe('hr', 'V29 pin (b): the HR step left HR while HR members are only on leave')
        ->and(v29NeverDecides($this->w->deputy, $step))->toBeTrue('V29 pin (b): the Deputy decides while active HR users exist')
        ->and(v29NeverDecides($this->w->ceo, $step))->toBeTrue('V29 pin (b): the CEO decides');
});

it('V29 pin (b): with no active HR user at all an employee\'s request goes to the Deputy, never the CEO', function () {
    foreach ([$this->w->admin, $this->w->hr] as $member) {
        $member->forceFill(['is_active' => false])->save();
    }
    $id = v29Submit($this->w->opsWorker, 'administrative_need');
    $step = v29Pending($id);
    expect(($step?->assigned_role ?? null) === 'deputy_ceo' || ($step?->assigned_employee_id ?? null) === $this->w->deputy->employee_id)
        ->toBeTrue('V29 pin (b): with no active HR user the step does not go to the Deputy')
        ->and(v29NeverDecides($this->w->ceo, $step))->toBeTrue('V29 pin (b): the CEO decides');
});

it('V29 pin (a): a skipped manager step records the reason no_department_manager', function (string $who) {
    $id = v29Submit($who === 'manager' ? $this->w->manager : $this->w->opsWorker, 'memo');
    $skipped = collect(v29Steps($id))->firstWhere('approver_kind', 'department_manager');
    expect($skipped?->status)->toBe('skipped', "V29 pin (a) {$who}: the manager step is not skipped")
        ->and($skipped?->skip_reason)->toBe('no_department_manager', "V29 pin (a) {$who}: wrong skip reason")
        ->and($skipped?->assigned_employee_id)->toBeNull("V29 pin (a) {$who}: a skipped step still names an assignee");
})->with(['manager', 'no-manager department']);

it('V29 pin (e): an HR member in a department with a manager: that manager first, then another HR member', function () {
    $hrInIt = moveUserToDepartment(userWithRoleList(Role::Hr), $this->w->it);
    $id = v29Submit($hrInIt, 'administrative_need');
    $first = v29Pending($id);
    expect($first?->assigned_employee_id)->toBe($this->w->manager->employee_id, 'V29 pin (e): the HR member\'s own manager is not first');
    v29Act($this->w->manager, $first->id)->assertOk();
    $second = v29Pending($id);
    expect($second?->assigned_role ?? null)->toBe('hr', 'V29 pin (e): the second step is not HR')
        ->and(v29NeverDecides($hrInIt, $second))->toBeTrue('V29 pin (e): the HR requester decides its own HR step')
        ->and(v29Act($this->w->hr, $second->id)->status())->toBe(200, 'V29 pin (e): another HR member cannot decide');
});
