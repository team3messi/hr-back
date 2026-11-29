<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision V29 (1)–(4), FULL tier, security review, 2026-11-24). Target: tests/Security/Workflow/.
 * Every V29 chain, for each of the five request types (dataset): see V29Support.php for the decision text.
 *  (1) an employee's request: its department manager first, then HR; never the CEO, the Deputy or a parent manager;
 *  (2) a department manager's own request: no manager step (never a parent-department manager, never itself): HR;
 *  (3) a department without a manager: straight to HR (never a parent manager, the CEO or the Deputy);
 *  (4) SUPERSEDED by V44 (client decision, 2026-11-25): an active HR member's own request is approved at once (the
 *      earlier steps skipped, the last approved by the HR member, reason hr_auto_approved); nobody else, never the
 *      CEO or the Deputy, is asked.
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

it('V44 (supersedes V29 (4)): an HR member\'s own request is approved at once, by nobody else, never the CEO or the Deputy', function (string $type) {
    $id = v29Submit($this->w->admin, $type);
    $steps = collect(v29Steps($id));
    $instance = DB::table('approval_instances')->where('subject_id', $id)->first();
    $last = $steps->last();

    expect($instance?->status)->toBe('approved', "V44 {$type}: an HR member's own request is not approved at once")
        ->and($steps->firstWhere('status', 'pending'))->toBeNull("V44 {$type}: a step is still pending")
        ->and($last?->status)->toBe('approved')
        ->and($last?->decided_by_user_id)->toBe($this->w->admin->id, "V44 {$type}: the last step is not recorded as the HR member's")
        ->and($steps->slice(0, -1)->every(fn (object $step): bool => $step->status === 'skipped' && $step->skip_reason === 'hr_auto_approved'))
        ->toBeTrue("V44 {$type}: an earlier step is not skipped as hr_auto_approved")
        ->and(array_values(array_intersect(v29Assignees($id), ($this->never)())))->toBe([], "V44 {$type}: a step went to the CEO, the Deputy or a parent manager");
})->with(fn () => v29Types());

it('V44: also with no other HR member available, an HR member\'s own request is approved at once (no Deputy step)', function (string $case) {
    if ($case === 'deactivated') {
        $this->w->hr->forceFill(['is_active' => false])->save();
    } else {
        lvRequest($this->w->hr->employee, lvType('annual'), ['2026-12-01']); // approved leave covering today
    }
    $id = v29Submit($this->w->admin, 'leave');

    expect(DB::table('approval_instances')->where('subject_id', $id)->value('status'))->toBe('approved', "V44 ({$case}): not approved at once")
        ->and(array_values(array_intersect(v29Assignees($id), ($this->never)())))->toBe([], "V44 ({$case}): a step went to the CEO or the Deputy");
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

it('V44 (supersedes V29 pin (e)): an HR member in a department with a manager: approved at once, the manager is never asked', function () {
    $hrInIt = moveUserToDepartment(userWithRoleList(Role::Hr), $this->w->it);
    $id = v29Submit($hrInIt, 'administrative_need');

    expect(DB::table('approval_instances')->where('subject_id', $id)->value('status'))->toBe('approved', 'V44 pin (e): not approved at once')
        ->and(v29Assignees($id))->not->toContain($this->w->manager->employee_id, 'V44 pin (e): the HR member\'s manager was asked');
});
