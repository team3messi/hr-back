<?php

declare(strict_types=1);

/*
 * Shared support for the V29 approval-routing specs (owner decision V29, docs/DECISIONS.md; FULL tier, security review,
 * 2026-11-24). Not a test file.
 * DECIDED (V29): every approval chain (leave, administrative_need, fingerprint_correction, item_request, memo; NOT
 * complaints): (1) employee → its department manager, then HR; (2) a manager's own request skips the manager step,
 * straight to HR; (3) a department without a manager → straight to HR (never a parent-department manager); (4) an HR
 * member's own request → another ACTIVE HR member; only when none is available (none, or all on approved leave covering
 * today) → deputy_ceo; never the CEO; (5) the CEO and the Deputy never get a step otherwise (inbox, notifications,
 * approve / reject), including via delegations, reroutes, escalations, last resort and reassignment; (6) nobody approves
 * its own request, also as a delegate; (7) the chain editor refuses ceo / deputy_ceo steps (422).
 * PICK (in flight): the rules apply to steps created from now on; existing instances keep their snapshot.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;
use Modules\Organization\Models\Department;
use Modules\Store\Models\StoreItem;

require_once dirname(__DIR__, 2).'/Feature/Requests/needs_helpers.php';
require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

if (! function_exists('v29World')) {
    /** needsWorld (gm [topManager] ⊃ it [manager]; ops without a manager; employee + colleague in IT; admin + hr (HR) in ops; deputy) + the CEO and a worker in a manager-less child of gm (bare). */
    function v29World(): stdClass
    {
        $w = needsWorld();
        $w->ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $w->gm);
        // A manager-less department UNDER gm (whose manager must never be reached by climbing).
        $w->bare = Department::factory()->childOf($w->gm)->create();
        $w->opsWorker = moveUserToDepartment(userWithRoleList(), $w->bare);
        ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);

        return $w;
    }

    function v29As(User $u): void
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($u->fresh());
    }

    /** The five V29 request types → a valid own submission by $u; returns the request id. */
    function v29Submit(User $u, string $type): string
    {
        v29As($u);
        $r = match ($type) {
            'leave' => test()->postJson('/api/v1/leave-requests', ['leave_type_id' => LeaveType::query()->where('code', 'unpaid')->value('id'), 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-07']),
            'administrative_need' => test()->postJson('/api/v1/administrative-needs', ['title' => 'قرطاسية', 'description' => 'أقلام']),
            'fingerprint_correction' => test()->postJson('/api/v1/attendance/corrections', ['date' => '2026-11-30', 'requested_out' => '16:00', 'reason' => 'نسي البصمة']),
            'item_request' => test()->postJson('/api/v1/item-requests', ['lines' => [['item_id' => StoreItem::factory()->create()->id, 'quantity' => '1']]]),
            'memo' => test()->postJson('/api/v1/memos', ['type' => 'problem', 'subject' => 'عطل', 'body' => 'x']),
        };
        expect($r->status())->toBe(201, "setup: {$type} submission answered {$r->status()} ".mb_substr((string) $r->getContent(), 0, 200));

        return (string) $r->json('data.id');
    }

    /** @return list<object> the steps of the request's approval instance, by position */
    function v29Steps(string $subjectId): array
    {
        $instance = DB::table('approval_instances')->where('subject_id', $subjectId)->value('id');
        expect($instance)->not->toBeNull('setup: no approval instance');

        return DB::table('approval_instance_steps')->where('approval_instance_id', $instance)->orderBy('position')->get()->all();
    }

    function v29Pending(string $subjectId): ?object
    {
        return collect(v29Steps($subjectId))->firstWhere('status', 'pending');
    }

    function v29Act(User $u, string $stepId, string $verb = 'approve'): TestResponse
    {
        v29As($u);
        DB::beginTransaction();
        try {
            $r = test()->postJson("/api/v1/approval-steps/{$stepId}/{$verb}", $verb === 'reject' ? ['note' => 'no'] : []);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $r;
    }

    /** @return list<string> every assignee (employee ids and roles) a request's steps have had */
    function v29Assignees(string $subjectId): array
    {
        return collect(v29Steps($subjectId))->flatMap(fn (object $s): array => array_filter([$s->assigned_employee_id ?? null, isset($s->assigned_role) ? 'role:'.$s->assigned_role : null]))->unique()->values()->all();
    }

    /** True when the step offers no decision to $u: not in its inbox, and approve and reject both answer 403 / 404. */
    function v29NeverDecides(User $u, object $step): bool
    {
        v29As($u);
        $inbox = collect((array) test()->getJson('/api/v1/approvals/inbox?per_page=100')->json('data'))->pluck('step.id')->all();

        return ! in_array($step->id, $inbox, true)
            && in_array(v29Act($u, $step->id)->status(), [403, 404], true)
            && in_array(v29Act($u, $step->id, 'reject')->status(), [403, 404], true);
    }

    function v29Types(): array
    {
        return ['leave', 'administrative_need', 'fingerprint_correction', 'item_request', 'memo'];
    }
}
