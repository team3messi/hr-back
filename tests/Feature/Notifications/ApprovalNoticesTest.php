<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Workflow\Actions\RevokeDelegation;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\World;

require_once dirname(__DIR__).'/Calendar/helpers.php';
require_once dirname(__DIR__).'/Letters/LetterHelpers.php';

/*
 * #18: the notices of schedule overrides waiting for a second person, delegations and thank-you letters awaiting
 * approval: who gets each one (in-app; email follows the same Notifier), and who never does (the actor).
 */

/** @return list<string> the notification kinds a user received, in order */
function anKinds(User $user): array
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('created_at')->orderBy('id')->pluck('type')->all();
}

function anBody(User $user, string $kind): string
{
    return (string) json_decode((string) DB::table('notifications')->where('notifiable_id', $user->id)->where('type', $kind)->latest('created_at')->value('data'), true)['body'];
}

function anDelegate(Employee $delegate, array $extra = []): array
{
    return ['delegate_employee_id' => $delegate->id, 'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25', 'reason' => 'Travel', ...$extra];
}

function anDraft(array $u, string $by, string $for): void
{
    ltrAs($u[$by]);
    test()->postJson('/api/v1/thank-you-letters', ['employee_id' => $u[$for]->employee_id, 'subject' => 'شكر', 'reason' => 'إنجاز'])->assertCreated();
}

describe('schedule overrides', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-22 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
        $this->lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
        $this->department = Department::factory()->create();
        Employee::factory()->inDepartment($this->department)->create();
        $this->hr1 = userWithRoleList(Role::Hr);
        $this->hr2 = userWithRoleList(Role::Hr);
        $this->ceo = userWithRoleList(Role::Ceo);
        $this->deputy = userWithRoleList(Role::DeputyCeo);
        $this->employee = userWithRoleList();
        $this->payload = [
            'work_schedule_id' => $this->lenient->id, 'name_ar' => 'دوام رمضان', 'name_en' => 'Ramadan', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-30',
            'applies_to_everyone' => false, 'department_ids' => [$this->department->id],
        ];
    });

    it('tells every possible approver about a pending override, never the requester or anyone else', function () {
        actingAsUser($this->hr1);
        $this->postJson('/api/v1/schedule-overrides', $this->payload)->assertStatus(202);

        foreach ([$this->hr2, $this->ceo, $this->deputy] as $approver) {
            expect(anKinds($approver))->toBe(['schedule_override.pending_create']);
        }
        expect(anKinds($this->hr1))->toBe([])->and(anKinds($this->employee))->toBe([]);
        expect(anBody($this->hr2, 'schedule_override.pending_create'))->toContain('دوام رمضان');
    });

    it('tells the requester when it is approved, and never the approver', function () {
        actingAsUser($this->hr1);
        $id = $this->postJson('/api/v1/schedule-overrides', $this->payload)->assertStatus(202)->json('data.id');
        actingAsUser($this->hr2);
        $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();

        expect(anKinds($this->hr1))->toBe(['schedule_override.approved'])
            ->and(anKinds($this->hr2))->toBe(['schedule_override.pending_create']);
    });

    it('asks approvers about a proposed edit and a deletion, then tells the requester of a rejection with its note', function () {
        actingAsUser($this->hr1);
        $id = $this->postJson('/api/v1/schedule-overrides', $this->payload)->assertStatus(202)->json('data.id');
        actingAsUser($this->hr2);
        $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();

        actingAsUser($this->hr1);
        $this->patchJson("/api/v1/schedule-overrides/{$id}", ['ends_on' => '2026-11-25'])->assertStatus(202);
        expect(anKinds($this->ceo))->toContain('schedule_override.pending_changes')
            ->and(anKinds($this->hr1))->not->toContain('schedule_override.pending_changes');

        actingAsUser($this->deputy);
        $this->postJson("/api/v1/schedule-overrides/{$id}/reject", ['note' => 'التاريخ غير صحيح'])->assertOk();
        expect(anKinds($this->hr1))->toContain('schedule_override.rejected')
            ->and(anBody($this->hr1, 'schedule_override.rejected'))->toContain('التاريخ غير صحيح')
            ->and(anKinds($this->deputy))->not->toContain('schedule_override.rejected');

        actingAsUser($this->hr1);
        $this->deleteJson("/api/v1/schedule-overrides/{$id}")->assertStatus(202);
        expect(anKinds($this->hr2))->toContain('schedule_override.pending_deletion')
            ->and(anKinds($this->hr1))->not->toContain('schedule_override.pending_deletion');
    });

    it('tells nobody when the requester withdraws their own request', function () {
        actingAsUser($this->hr1);
        $id = $this->postJson('/api/v1/schedule-overrides', $this->payload)->assertStatus(202)->json('data.id');
        $this->postJson("/api/v1/schedule-overrides/{$id}/withdraw")->assertOk();

        expect(anKinds($this->hr1))->toBe([])
            ->and(anKinds($this->hr2))->toBe(['schedule_override.pending_create']);
    });

    it('sends nothing for an override that applies at once (future only)', function () {
        actingAsUser($this->hr1);
        $this->postJson('/api/v1/schedule-overrides', [...$this->payload, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-05'])->assertCreated();

        expect(anKinds($this->hr2))->toBe([])->and(anKinds($this->ceo))->toBe([]);
    });
});

describe('delegations', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-19 10:00:00');
        $this->w = World::build();
        $this->delegate = World::employee($this->w->it);
        $this->managerUser = World::user($this->w->manager);
        $this->delegateUser = World::user($this->delegate);
    });

    it('tells the delegate when a manager delegates, never the manager', function () {
        Sanctum::actingAs($this->managerUser);
        $this->postJson('/api/v1/delegations', anDelegate($this->delegate))->assertCreated();

        expect(anKinds($this->delegateUser))->toBe(['delegation.created_to_you'])
            ->and(anKinds($this->managerUser))->toBe([])
            ->and(anBody($this->delegateUser, 'delegation.created_to_you'))->toContain('2026-11-25');
    });

    it('tells the delegate and the manager when HR delegates for the manager, never HR', function () {
        Sanctum::actingAs($this->w->hr);
        $this->postJson('/api/v1/delegations', anDelegate($this->delegate, ['delegator_employee_id' => $this->w->manager->id]))->assertCreated();

        expect(anKinds($this->delegateUser))->toBe(['delegation.created_to_you'])
            ->and(anKinds($this->managerUser))->toBe(['delegation.created_for_you'])
            ->and(anKinds($this->w->hr))->toBe([]);
    });

    it('tells the delegate of a revocation by the manager, and both of a revocation by the system', function () {
        Sanctum::actingAs($this->managerUser);
        $id = $this->postJson('/api/v1/delegations', anDelegate($this->delegate))->assertCreated()->json('data.id');
        $this->postJson("/api/v1/delegations/{$id}/revoke")->assertOk();

        expect(anKinds($this->delegateUser))->toBe(['delegation.created_to_you', 'delegation.revoked_to_you'])
            ->and(anKinds($this->managerUser))->toBe([]);

        $second = $this->postJson('/api/v1/delegations', anDelegate($this->delegate, ['starts_on' => '2026-11-20']))->assertCreated()->json('data.id');
        app(RevokeDelegation::class)->handle(Delegation::query()->findOrFail($second), null, 'terminated');

        expect(anKinds($this->delegateUser))->toContain('delegation.revoked_to_you')
            ->and(anKinds($this->managerUser))->toBe(['delegation.revoked_for_you']);
    });
});

describe('thank-you letters awaiting approval', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-22 10:00:00');
        $this->u = ltrOrg();
    });

    it('tells the CEO about HR\'s draft, never HR, the Deputy or the employee', function () {
        anDraft($this->u, 'H', 'E');

        expect(anKinds($this->u['C']))->toBe(['thank_you.awaiting_approval'])
            ->and(anKinds($this->u['H']))->toBe([])
            ->and(anKinds($this->u['A']))->toBe([])
            ->and(anKinds($this->u['E']))->toBe([])
            ->and(anBody($this->u['C'], 'thank_you.awaiting_approval'))->toContain((string) $this->u['E']->employee->full_name_ar);
    });

    it('tells the Deputy CEO about a letter to the CEO, never the CEO', function () {
        anDraft($this->u, 'H', 'C');

        expect(anKinds($this->u['A']))->toBe(['thank_you.awaiting_approval'])
            ->and(anKinds($this->u['C']))->toBe([]);
    });

    it('tells nobody when the CEO drafts a letter they approve themselves', function () {
        anDraft($this->u, 'C', 'E');

        expect(anKinds($this->u['C']))->toBe([])->and(anKinds($this->u['A']))->toBe([]);
    });
});
