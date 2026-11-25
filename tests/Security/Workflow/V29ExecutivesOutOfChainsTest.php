<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision V29 (5)–(7) and the V29 pins (c), (d), (f), FULL tier, security review, 2026-11-24).
 * Target: tests/Security/Workflow/. Decision text: V29Support.php.
 *  (c)   an overdue department-manager step (workflow:process-deadlines) escalates to HR (escalation_level + 1), never
 *        to a manager above, the CEO or the Deputy; at the HR step the HR-own-request → deputy_ceo fallback still applies;
 *  (5)   the CEO and the Deputy never get a step: reassignment when the assignee becomes unusable lands on HR;
 *  (d)   POST delegations with a CEO / Deputy delegate → 422; an existing delegation to them never routes a step to them;
 *  (6)   nobody approves their own request, also as a delegate of its manager;
 *  (7)   PUT approval-chains/{id}/steps refuses ceo / deputy_ceo steps (422), for every V29 chain; hr still accepted;
 *  (f)   open steps already assigned to ceo / deputy_ceo or to an out-of-department manager are re-routed once by
 *        workflow:reroute-v29; decided steps are never touched; a second run changes nothing.
 * Accepted 2026-11-24 (security review): untagged guards.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;
use Modules\Workflow\Actions\RerouteIneligibleApprovers;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\Delegation;

require_once __DIR__.'/V29Support.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = v29World();
});

function v29Overdue(object $step): void
{
    DB::table('approval_instance_steps')->where('id', $step->id)->update(['escalate_at' => now()->subMinute()]);
    Artisan::call('workflow:process-deadlines');
}

function v29Fresh(object $step): object
{
    return DB::table('approval_instance_steps')->where('id', $step->id)->first();
}

function v29IsDeputy(object $step, stdClass $w): bool
{
    return ($step->assigned_role ?? null) === 'deputy_ceo' || ($step->assigned_employee_id ?? null) === $w->deputy->employee_id;
}

describe('V29 pin (c): escalation of an overdue manager step', function () {
    it('escalates to HR (escalation_level + 1), never to the manager above, the CEO or the Deputy', function (string $type) {
        $id = v29Submit($this->w->employee, $type);
        $step = v29Pending($id);
        expect($step?->assigned_employee_id)->toBe($this->w->manager->employee_id, 'setup: the first step is not the IT manager');
        v29Overdue($step);
        $after = collect(v29Steps($id))->firstWhere('status', 'pending');
        expect($after?->assigned_role ?? null)->toBe('hr', "V29 (c) {$type}: the overdue manager step did not escalate to HR")
            ->and($after?->assigned_employee_id ?? null)->not->toBe($this->w->topManager->employee_id, "V29 (c) {$type}: escalated to the manager above")
            ->and((int) ($after?->escalation_level ?? 0))->toBe(1, "V29 (c) {$type}: escalation_level not raised")
            ->and(v29NeverDecides($this->w->topManager, $after))->toBeTrue("V29 (c) {$type}: the manager above decides")
            ->and(v29NeverDecides($this->w->ceo, $after))->toBeTrue("V29 (c) {$type}: the CEO decides")
            ->and(v29NeverDecides($this->w->deputy, $after))->toBeTrue("V29 (c) {$type}: the Deputy decides");
    })->with(fn () => v29Types());

    it('an HR member\'s escalated request with no other HR member available goes to the Deputy, never the CEO', function () {
        $hrInIt = moveUserToDepartment(userWithRoleList(Role::Hr), $this->w->it);
        foreach ([$this->w->admin, $this->w->hr] as $member) {
            lvRequest($member->employee, lvType('annual'), ['2026-12-01']);
        }
        $id = v29Submit($hrInIt, 'administrative_need');
        v29Overdue(v29Pending($id));
        $after = v29Pending($id);
        expect($after !== null && v29IsDeputy($after, $this->w))->toBeTrue('V29 (c): the HR-own fallback did not reach the Deputy')
            ->and(v29NeverDecides($this->w->ceo, $after))->toBeTrue('V29 (c): the CEO decides')
            ->and(v29NeverDecides($hrInIt, $after))->toBeTrue('V29 (c): the requester decides its own request');
    });
});

describe('V29 (5): reassignment when the assignee becomes unusable', function () {
    it('a manager step whose manager loses its account moves to HR, never up the tree, the CEO or the Deputy', function () {
        $id = v29Submit($this->w->employee, 'leave');
        $step = v29Pending($id);
        $this->w->manager->forceFill(['is_active' => false])->save();
        app(RerouteIneligibleApprovers::class)->handle([$this->w->manager->employee_id]);
        $after = v29Pending($id);
        expect($after?->assigned_role ?? null)->toBe('hr', 'V29 (5): the reassigned step is not with HR')
            ->and(v29NeverDecides($this->w->topManager, $after))->toBeTrue('V29 (5): the manager above decides')
            ->and(v29NeverDecides($this->w->ceo, $after))->toBeTrue('V29 (5): the CEO decides')
            ->and(v29NeverDecides($this->w->deputy, $after))->toBeTrue('V29 (5): the Deputy decides');
    });
});

describe('V29 pin (d) and (6): delegations', function () {
    it('refuses a CEO or Deputy as delegate (422, no row)', function (string $who) {
        v29As($this->w->manager);
        $before = Delegation::query()->count();
        $r = $this->postJson('/api/v1/delegations', [
            'delegate_employee_id' => $this->w->{$who}->employee_id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-05',
        ]);
        expect($r->status())->toBe(422, "V29 (d): a {$who} delegate answered {$r->status()}")
            ->and(Delegation::query()->count())->toBe($before, "V29 (d): a {$who} delegation was stored");
    })->with(['ceo', 'deputy']);

    it('an existing delegation to the CEO or Deputy never gives them the step', function (string $who) {
        Delegation::factory()->create(['delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $this->w->{$who}->employee_id]);
        $id = v29Submit($this->w->employee, 'memo');
        $step = v29Pending($id);
        expect(v29NeverDecides($this->w->{$who}, $step))->toBeTrue("V29 (d): the {$who} decides through a delegation")
            ->and(v29Assignees($id))->not->toContain($this->w->{$who}->employee_id);
    })->with(['ceo', 'deputy']);

    it('V29 (6): an employee delegated by its manager never approves its own request', function (string $type) {
        Delegation::factory()->create(['delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $this->w->employee->employee_id]);
        $id = v29Submit($this->w->employee, $type);
        expect(v29NeverDecides($this->w->employee, v29Pending($id)))->toBeTrue("V29 (6) {$type}: the requester decides as its manager's delegate");
    })->with(fn () => v29Types());

    it('V29 (6): an HR member never approves its own request, also when delegated by its manager', function () {
        $hrInIt = moveUserToDepartment(userWithRoleList(Role::Hr), $this->w->it);
        Delegation::factory()->create(['delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $hrInIt->employee_id]);
        $id = v29Submit($hrInIt, 'leave');
        expect(v29NeverDecides($hrInIt, v29Pending($id)))->toBeTrue('V29 (6): the HR requester decides its manager step as delegate');
        v29Act($this->w->manager, v29Pending($id)->id)->assertOk();
        expect(v29NeverDecides($hrInIt, v29Pending($id)))->toBeTrue('V29 (6): the HR requester decides its own HR step');
    });
});

describe('V29 (7): the chain editor', function () {
    it('refuses ceo and deputy_ceo steps (422) on every V29 chain, and keeps the chain unchanged', function (string $type, string $role) {
        Sanctum::actingAs($this->w->admin);
        $chain = ApprovalChain::query()->where('request_type', $type === 'item_request' ? 'store_item' : $type)->first()
            ?? ApprovalChain::query()->where('request_type', $type)->first();
        expect($chain)->not->toBeNull("setup: no chain for {$type}");
        $before = DB::table('approval_chain_steps')->where('approval_chain_id', $chain->id)->orderBy('position')->get(['approver_kind', 'approver_role'])->toJson();
        $r = $this->putJson("/api/v1/approval-chains/{$chain->id}/steps", ['steps' => [
            ['approver_kind' => 'department_manager', 'label_ar' => 'المدير'],
            ['approver_kind' => 'role', 'approver_role' => $role, 'label_ar' => 'x'],
        ]]);
        expect($r->status())->toBe(422, "V29 (7) {$type}: a {$role} step answered {$r->status()}")
            ->and(DB::table('approval_chain_steps')->where('approval_chain_id', $chain->id)->orderBy('position')->get(['approver_kind', 'approver_role'])->toJson())
            ->toBe($before, "V29 (7) {$type}: the chain changed");
    })->with(fn () => v29Types())->with(['ceo', 'deputy_ceo']);

    it('still accepts a manager + hr chain (guard)', function () {
        Sanctum::actingAs($this->w->admin);
        $chain = ApprovalChain::query()->where('request_type', 'leave')->sole();
        $this->putJson("/api/v1/approval-chains/{$chain->id}/steps", ['steps' => [
            ['approver_kind' => 'department_manager', 'label_ar' => 'المدير'],
            ['approver_kind' => 'role', 'approver_role' => 'hr', 'label_ar' => 'الموارد البشرية'],
        ]])->assertOk();
    });
});

describe('V29 pin (f): workflow:reroute-v29 for steps already in flight', function () {
    it('re-routes open steps held by the CEO, the Deputy or an out-of-department manager, once; decided steps are untouched', function () {
        $toCeo = v29Submit($this->w->employee, 'memo');
        $toDeputy = v29Submit($this->w->colleague, 'administrative_need');
        $toTop = v29Submit($this->w->opsWorker, 'leave'); // the bare department's request
        $decided = v29Submit($this->w->employee, 'administrative_need');
        $decidedStep = v29Pending($decided);
        v29Act($this->w->manager, $decidedStep->id)->assertOk();
        // Snapshots as an older engine left them (pre-V29 assignments).
        DB::table('approval_instance_steps')->where('id', v29Pending($toCeo)->id)->update(['approver_kind' => 'role', 'approver_role' => 'ceo', 'assigned_role' => 'ceo', 'assigned_employee_id' => null, 'assigned_department_id' => null]);
        DB::table('approval_instance_steps')->where('id', v29Pending($toDeputy)->id)->update(['approver_kind' => 'role', 'approver_role' => 'deputy_ceo', 'assigned_role' => 'deputy_ceo', 'assigned_employee_id' => null, 'assigned_department_id' => null]);
        DB::table('approval_instance_steps')->where('id', v29Pending($toTop)->id)->update(['approver_kind' => 'department_manager', 'approver_role' => null, 'assigned_role' => null, 'assigned_employee_id' => $this->w->topManager->employee_id, 'assigned_department_id' => $this->w->gm->id]);
        $decidedRow = v29Fresh($decidedStep);

        expect(Artisan::call('workflow:reroute-v29'))->toBe(0, 'V29 (f): workflow:reroute-v29 failed or is missing');

        foreach (['ceo' => $toCeo, 'deputy' => $toDeputy, 'top manager' => $toTop] as $label => $id) {
            $step = v29Pending($id);
            expect($step?->assigned_role ?? null)->toBe('hr', "V29 (f) {$label}: the open step was not re-routed to HR")
                ->and(v29NeverDecides($this->w->ceo, $step))->toBeTrue("V29 (f) {$label}: the CEO still decides")
                ->and(v29NeverDecides($this->w->deputy, $step))->toBeTrue("V29 (f) {$label}: the Deputy still decides")
                ->and(v29NeverDecides($this->w->topManager, $step))->toBeTrue("V29 (f) {$label}: the manager above still decides");
        }
        expect(json_encode(v29Fresh($decidedStep)))->toBe(json_encode($decidedRow), 'V29 (f): a decided step was changed');

        $snapshot = DB::table('approval_instance_steps')->orderBy('id')->get()->toJson();
        $events = DB::table('approval_events')->count();
        Artisan::call('workflow:reroute-v29');
        expect(DB::table('approval_instance_steps')->orderBy('id')->get()->toJson())->toBe($snapshot, 'V29 (f): a second run changed steps')
            ->and(DB::table('approval_events')->count())->toBe($events, 'V29 (f): a second run wrote events');
    });
});

describe('V29 (5): notifications', function () {
    it('the CEO and the Deputy receive no notification from any V29 chain, through submission, approval or escalation', function () {
        foreach (v29Types() as $type) {
            foreach ([$this->w->employee, $this->w->manager, $this->w->opsWorker, $this->w->admin] as $requester) {
                $id = v29Submit($requester, $type);
                if (($step = v29Pending($id)) !== null && $step->assigned_employee_id !== null) {
                    v29Overdue($step);
                }
            }
        }
        foreach (['ceo', 'deputy'] as $who) {
            $count = DB::table('notifications')->where('notifiable_id', $this->w->{$who}->id)->count();
            expect($count)->toBe(0, "V29 (5): the {$who} received {$count} notification(s) from V29 chains");
        }
    });
});
